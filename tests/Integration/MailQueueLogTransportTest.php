<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Models\CompetitionNotification;
use App\Services\EmailService;
use App\Services\NotificationService;
use Tests\TestCase;

/**
 * Integrációs teszt a valódi EmailService 'log' átvitelével.
 *
 * A teljes út hamis küldő nélkül: a kérés útja előjegyez (a naplóba ekkor
 * még semmi nem kerül), a háttérfeldolgozó (processBatch()) adagokban
 * kiküldi a leveleket egy ideiglenes naplófájlba, végül az értesítések
 * 'sent' állapotba zárulnak a valós darabszámokkal.
 *
 * **Validates: Requirements 3.9**
 */
class MailQueueLogTransportTest extends TestCase
{
    private const MEMBER_COUNT = 12;
    private const BATCH_LIMIT = 5;
    private const TIME_BUDGET = 45;

    private string $logDir;
    private string $logPath;
    private EmailService $emailService;
    private NotificationService $service;

    protected function setUp(): void
    {
        parent::setUp();

        // A CompetitionNotification::findDueForRegistrationOpen() MySQL NOW()-t
        // használ, ezt az SQLite-on PHP függvénnyel pótoljuk.
        $this->db->sqliteCreateFunction('NOW', static fn (): string => date('Y-m-d H:i:s'));

        // Még nem létező alkönyvtár: a log átvitel maga hozza létre
        $this->logDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR
            . 'mail-queue-log-' . bin2hex(random_bytes(6));
        $this->logPath = $this->logDir . DIRECTORY_SEPARATOR . 'mail.log';

        $this->emailService = new EmailService([
            'transport' => 'log',
            'log_path' => $this->logPath,
            'host' => '',
            'port' => 587,
            'username' => '',
            'password' => '',
            'encryption' => 'tls',
            'from_address' => 'info@okanyibiliard.hu',
            'from_name' => 'Okányi Biliárd Klub',
        ]);

        $this->service = new NotificationService($this->db, $this->emailService);

        $this->seedMembers(self::MEMBER_COUNT);
    }

    protected function tearDown(): void
    {
        if (is_file($this->logPath)) {
            unlink($this->logPath);
        }

        if (is_dir($this->logDir)) {
            rmdir($this->logDir);
        }

        parent::tearDown();
    }

    public function testQueuedNotificationsAreWrittenToLogByProcessor(): void
    {
        $announced = $this->createCompetition('Tavaszi kupa – Ünnepi forduló');
        $opened = $this->createCompetition('Nyári "8-as" bajnokság & kupa');

        $announcedResult = $this->service->notifyAnnounced($announced);
        $openedResult = $this->service->notifyRegistrationOpen($opened);

        $this->assertSame(self::MEMBER_COUNT, $announcedResult['queued']);
        $this->assertSame(self::MEMBER_COUNT, $openedResult['queued']);

        // Nevezési visszaigazolás, ugyanúgy, ahogy a CompetitionService teszi
        $confirmation = $this->emailService->buildRegistrationConfirmation([
            'competitionName' => $opened['name'],
            'competitionDate' => $opened['date'],
            'competitionVenue' => $opened['venue'],
            'fullName' => 'Nevező Ödön',
            'email' => 'nevezo@example.com',
            'phone' => '+36301234567',
        ]);

        $this->assertTrue($this->service->getMailQueueService()->enqueueOne(
            'r:reg-001',
            'nevezo@example.com',
            $confirmation['subject'],
            $confirmation['html']
        ));

        // A kérés útja nem küld: a napló még nem létezik
        $this->assertSame([], $this->readLogEntries(), 'Az előjegyzés közben levél került a naplóba');

        $this->drainQueue();

        $entries = $this->readLogEntries();
        $expectedTotal = 2 * self::MEMBER_COUNT + 1;
        $this->assertCount($expectedTotal, $entries);

        // Címzettenként és tárgyanként pontosan egy levél
        $expectedPairs = [];

        foreach ($this->memberEmails() as $email) {
            $expectedPairs[] = $email . ' | Új verseny: ' . $announced['name'];
            $expectedPairs[] = $email . ' | Megnyílt a nevezés: ' . $opened['name'];
        }

        $expectedPairs[] = 'nevezo@example.com | Nevezés visszaigazolás - ' . $opened['name'];

        $actualPairs = array_map(
            static fn (array $entry): string => $entry['to'] . ' | ' . $entry['subject'],
            $entries
        );

        sort($expectedPairs);
        sort($actualPairs);

        $this->assertSame($expectedPairs, $actualPairs);

        // A naplóba a levél szöveges változata kerül, a verseny nevével
        foreach ($entries as $entry) {
            $this->assertSame('Okányi Biliárd Klub <info@okanyibiliard.hu>', $entry['from']);
            $this->assertStringContainsString(
                str_contains($entry['subject'], $announced['name']) ? $announced['name'] : $opened['name'],
                $entry['body']
            );
        }

        // Minden sorelem kiment
        $statuses = $this->db
            ->query('SELECT status, COUNT(*) AS n FROM mail_queue GROUP BY status')
            ->fetchAll(\PDO::FETCH_KEY_PAIR);

        $this->assertSame(['sent' => $expectedTotal], array_map('intval', $statuses));

        // Az értesítések a valós eredménnyel zárultak
        $this->assertNotificationSent($announced['id'], CompetitionNotification::KIND_ANNOUNCED);
        $this->assertNotificationSent($opened['id'], CompetitionNotification::KIND_REGISTRATION_OPEN);
    }

    /**
     * Adagok feldolgozása, amíg van függő sorelem.
     */
    private function drainQueue(): void
    {
        $queue = $this->service->getMailQueueService();
        $runs = 0;

        while ($this->pendingCount() > 0) {
            $this->assertLessThan(20, ++$runs, 'A levélsor nem ürült ki');

            $result = $queue->processBatch(self::BATCH_LIMIT, self::TIME_BUDGET);

            $this->assertLessThanOrEqual(self::BATCH_LIMIT, $result['sent'] + $result['failed']);
            $this->assertSame(0, $result['failed'], 'Sikertelen küldés a log átvitellel');
        }

        // 25 sorelem 5-ös adagokban
        $this->assertSame((int) ceil((2 * self::MEMBER_COUNT + 1) / self::BATCH_LIMIT), $runs);
    }

    private function pendingCount(): int
    {
        return (int) $this->db
            ->query("SELECT COUNT(*) FROM mail_queue WHERE status IN ('pending', 'sending')")
            ->fetchColumn();
    }

    private function assertNotificationSent(string $competitionId, string $kind): void
    {
        $stmt = $this->db->prepare(
            'SELECT status, queued_count, recipient_count, failed_count, last_error
             FROM competition_notifications
             WHERE competition_id = ? AND kind = ?'
        );
        $stmt->execute([$competitionId, $kind]);
        $row = $stmt->fetch();

        $this->assertIsArray($row, sprintf('Nincs %s értesítés', $kind));
        $this->assertSame('sent', $row['status']);
        $this->assertSame(self::MEMBER_COUNT, (int) $row['queued_count']);
        $this->assertSame(self::MEMBER_COUNT, (int) $row['recipient_count']);
        $this->assertSame(0, (int) $row['failed_count']);
        $this->assertNull($row['last_error']);
    }

    /**
     * A naplóbejegyzések fejlécei és szövege.
     *
     * @return array<array{from:string, to:string, subject:string, body:string}>
     */
    private function readLogEntries(): array
    {
        if (!is_file($this->logPath)) {
            return [];
        }

        $content = (string) file_get_contents($this->logPath);
        $chunks = explode(str_repeat('=', 72) . "\n", $content);
        $entries = [];

        foreach ($chunks as $chunk) {
            if (trim($chunk) === '') {
                continue;
            }

            [$header, $body] = explode(str_repeat('-', 72) . "\n", $chunk, 2) + [1 => ''];

            $this->assertMatchesRegularExpression('/^Feladó:  (.+)$/mu', $header);
            preg_match('/^Feladó:  (.+)$/mu', $header, $from);
            preg_match('/^Címzett: (.+)$/mu', $header, $to);
            preg_match('/^Tárgy:   (.+)$/mu', $header, $subject);

            $entries[] = [
                'from' => $from[1] ?? '',
                'to' => $to[1] ?? '',
                'subject' => $subject[1] ?? '',
                'body' => $body,
            ];
        }

        return $entries;
    }

    /**
     * @return array<string>
     */
    private function memberEmails(): array
    {
        return array_map(
            static fn (int $i): string => sprintf('tag%03d@example.com', $i),
            range(1, self::MEMBER_COUNT)
        );
    }

    private function seedMembers(int $count): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO users (id, name, email, phone, password_hash) VALUES (?, ?, ?, ?, ?)'
        );

        for ($i = 1; $i <= $count; $i++) {
            $stmt->execute([
                sprintf('user-%03d', $i),
                sprintf('Tag %03d', $i),
                sprintf('tag%03d@example.com', $i),
                '+36301234567',
                'hash',
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function createCompetition(string $name): array
    {
        $competition = [
            'id' => 'comp-' . bin2hex(random_bytes(4)),
            'name' => $name,
            'date' => date('Y-m-d H:i:s', strtotime('+14 days')),
            'venue' => 'Klubhelyiség',
            'registration_opens_at' => null,
            'registration_deadline' => date('Y-m-d H:i:s', strtotime('+7 days')),
        ];

        $this->db->prepare(
            'INSERT INTO competitions (id, name, date, venue, registration_opens_at, registration_deadline)
             VALUES (:id, :name, :date, :venue, :registration_opens_at, :registration_deadline)'
        )->execute($competition);

        return $competition;
    }
}
