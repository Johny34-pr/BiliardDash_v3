<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\CompetitionNotification;
use App\Models\MailQueue;
use App\Services\MailQueueService;
use App\Services\NotificationService;
use Tests\Support\FakeMailer;
use Tests\TestCase;

/**
 * Megőrzési tesztek: a versenyértesítők jelenlegi szabályai.
 *
 * A javítatlan kódon írt tesztek, amelyek a háttérküldésre átállás után is
 * változatlanul érvényes viselkedést rögzítik: kétszeres kiküldés elleni
 * védelem, részleges siker utáni zárolás, kihagyás tag nélkül, hibás cím
 * mellett a többiek kiszolgálása, és az esedékesség szabályai.
 *
 * A tesztek a „ki kapott / ki fog kapni levelet” kérdést egyetlen
 * segédmetóduson (deliveredOrQueuedRecipients()) át, az esedékes értesítések
 * indítását pedig a runDueRegistrationOpenNotices() segédmetóduson át
 * végzik. A javítás után (mail_queue, enqueue*) csak ezeket kell igazítani.
 *
 * **Validates: Requirements 3.1, 3.2, 3.3, 3.4, 3.6**
 */
class NotificationPreservationTest extends TestCase
{
    private FakeMailer $mailer;
    private NotificationService $service;
    private string $errorLogFile;
    private string|false $previousErrorLog;

    protected function setUp(): void
    {
        parent::setUp();

        // A CompetitionNotification::findDueForRegistrationOpen() MySQL NOW()-t
        // használ, ezt az SQLite-on PHP függvénnyel pótoljuk.
        $this->db->sqliteCreateFunction('NOW', static fn (): string => date('Y-m-d H:i:s'));

        // A sikertelen címek naplózását (error_log) ideiglenes fájlba irányítjuk
        $this->errorLogFile = tempnam(sys_get_temp_dir(), 'notif-log-');
        $this->previousErrorLog = ini_set('error_log', $this->errorLogFile);

        $this->mailer = new FakeMailer();
        $this->service = new NotificationService($this->db, $this->mailer);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->previousErrorLog === false ? '' : $this->previousErrorLog);
        if (is_file($this->errorLogFile)) {
            unlink($this->errorLogFile);
        }

        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // 3.1 Kétszeres indítás: egy értesítés, címzettenként egy levél
    // ------------------------------------------------------------------

    public function testRepeatedAnnouncementCreatesOneNotificationAndOneMailPerMember(): void
    {
        $members = $this->seedMembers(5);
        $competition = $this->createCompetition('Tavaszi kupa');

        $first = $this->service->notifyAnnounced($competition);
        $second = $this->service->notifyAnnounced($competition);

        $this->assertFalse($first['skipped']);
        $this->assertTrue($second['skipped'], 'A második indítás nem hagyta ki az értesítést');
        $this->assertNotEmpty($second['reason']);

        $this->assertSame(1, $this->countNotifications($competition['id'], CompetitionNotification::KIND_ANNOUNCED));
        $this->assertEachMemberOnce($members);
    }

    public function testRegistrationOpenFromButtonAndDueRunIsSentOnce(): void
    {
        $members = $this->seedMembers(4);
        $competition = $this->createCompetition('Nyári kupa', date('Y-m-d H:i:s', strtotime('-1 hour')));

        // Kézi gomb, majd vezérlőpult / időzített futás ugyanarra a versenyre
        $this->service->notifyRegistrationOpen($competition);
        $due = $this->runDueRegistrationOpenNotices();

        $this->assertSame([], $due, 'A már kiküldött értesítés újra esedékesnek látszott');
        $this->assertSame(
            1,
            $this->countNotifications($competition['id'], CompetitionNotification::KIND_REGISTRATION_OPEN)
        );
        $this->assertEachMemberOnce($members);
    }

    // ------------------------------------------------------------------
    // 3.2 Részleges siker után nincs teljes újraküldés
    // ------------------------------------------------------------------

    public function testPartialSuccessBlocksFullResend(): void
    {
        $members = $this->seedMembers(4);
        $this->mailer->failAddress($members[1]);
        $competition = $this->createCompetition('Téli kupa');

        $this->service->notifyAnnounced($competition);
        $retry = $this->service->notifyAnnounced($competition);

        $this->assertTrue($retry['skipped'], 'Részleges siker után az értesítés újraküldhető maradt');
        $this->assertSame(1, $this->countNotifications($competition['id'], CompetitionNotification::KIND_ANNOUNCED));

        // Az ismételt indítás senkinek nem küldött második levelet
        $this->assertEachMemberOnce($members);
    }

    // ------------------------------------------------------------------
    // 3.3 Nincs tag: kihagyás és visszajelzés
    // ------------------------------------------------------------------

    public function testNoMembersSkipsWithReasonAndLeavesNoNotification(): void
    {
        $competition = $this->createCompetition('Üres kupa');

        $announced = $this->service->notifyAnnounced($competition);
        $registrationOpen = $this->service->notifyRegistrationOpen($competition);

        foreach ([$announced, $registrationOpen] as $result) {
            $this->assertTrue($result['skipped']);
            $this->assertIsString($result['reason']);
            $this->assertNotSame('', $result['reason']);
        }

        $this->assertSame([], $this->deliveredOrQueuedRecipients());
        $this->assertSame(0, $this->countNotifications($competition['id']));

        // Az esedékes futás sem foglal le semmit tag nélkül
        $this->assertSame([], $this->runDueRegistrationOpenNotices());
        $this->assertSame(0, $this->countNotifications($competition['id']));
    }

    // ------------------------------------------------------------------
    // 3.4 Hibás cím mellett a többiek megkapják, a hibás naplózódik
    // ------------------------------------------------------------------

    public function testFailingAddressDoesNotStopOthersAndIsLogged(): void
    {
        $members = $this->seedMembers(5);
        $badAddress = $members[2];
        $this->mailer->failAddress($badAddress, 'Hibás postafiók');
        $competition = $this->createCompetition('Kupa hibás címmel');

        $this->service->notifyAnnounced($competition);

        $others = array_values(array_diff($members, [$badAddress]));
        $delivered = $this->deliveredRecipients();
        sort($delivered);
        sort($others);
        $this->assertSame($others, $delivered, 'A hibás cím mellett nem mindenki kapta meg a levelet');

        $this->assertContains($badAddress, $this->loggedFailedRecipients());
    }

    // ------------------------------------------------------------------
    // 3.6 Esedékesség: még nem nyílt meg / nyitott / lejárt / már kiment
    // ------------------------------------------------------------------

    public function testDueRegistrationOpenRules(): void
    {
        $members = $this->seedMembers(2);

        $this->createCompetition('Még nem nyílt', date('Y-m-d H:i:s', strtotime('+1 day')));
        $openedEarlier = $this->createCompetition('Már nyitott', date('Y-m-d H:i:s', strtotime('-1 hour')));
        $openImmediately = $this->createCompetition('Azonnal nyitott', null);
        $this->createCompetition(
            'Lejárt',
            date('Y-m-d H:i:s', strtotime('-3 days')),
            date('Y-m-d H:i:s', strtotime('-1 hour'))
        );
        $alreadySent = $this->createCompetition('Már kiment', date('Y-m-d H:i:s', strtotime('-2 hours')));
        $this->insertSentNotification($alreadySent['id'], CompetitionNotification::KIND_REGISTRATION_OPEN);

        $due = $this->runDueRegistrationOpenNotices();

        $names = array_column($due, 'competition');
        sort($names);
        $this->assertSame(['Azonnal nyitott', 'Már nyitott'], $names);

        // Csak a két esedékes verseny kapott új értesítést
        $notified = $this->db->query(
            "SELECT competition_id FROM competition_notifications WHERE kind = 'registration_open'"
        )->fetchAll(\PDO::FETCH_COLUMN);
        sort($notified);
        $expected = [$openedEarlier['id'], $openImmediately['id'], $alreadySent['id']];
        sort($expected);
        $this->assertSame($expected, $notified);

        // Minden tag versenyenként egy levelet kapott, a két esedékesről
        $counts = array_count_values($this->deliveredOrQueuedRecipients());
        foreach ($members as $email) {
            $this->assertSame(2, $counts[$email] ?? 0, "{$email} nem két levelet kapott");
        }

        // Ismételt futás: semmi sem esedékes többé
        $this->assertSame([], $this->runDueRegistrationOpenNotices());
    }

    // ------------------------------------------------------------------
    // Segédmetódusok: a javítás után csak ezeket kell igazítani
    // ------------------------------------------------------------------

    /**
     * Akiknek levél ment ki, vagy (a javítás után) akiknek levél van
     * előjegyezve; címzettenként annyiszor, ahány levél.
     *
     * Javítatlan kód: a küldő hívásai. Javított kód: a mail_queue sorelemei
     * (ott a küldő nem hívódik meg a kérés útján). A kettő összege mindkét
     * esetben a helyes eredményt adja.
     *
     * @return list<string>
     */
    private function deliveredOrQueuedRecipients(): array
    {
        $recipients = $this->mailer->recipients();

        if ($this->tableExists('mail_queue')) {
            $queued = $this->db->query('SELECT recipient FROM mail_queue')->fetchAll(\PDO::FETCH_COLUMN);
            $recipients = array_merge($recipients, $queued);
        }

        return array_values($recipients);
    }

    /**
     * Akik ténylegesen megkapták a levelet (sikeres küldés).
     *
     * A levélsort a háttérfeldolgozó módján (processBatch, a FakeMailer
     * küldővel) kiüríti, és a 'sent' állapotú sorelemek címzettjeit adja
     * vissza.
     *
     * @return list<string>
     */
    private function deliveredRecipients(): array
    {
        return $this->processedQueueRecipients(MailQueue::STATUS_SENT);
    }

    /**
     * A sikertelenként rögzített címek.
     *
     * A levélsort kiüríti (ld. deliveredRecipients()), és a 'failed'
     * állapotú sorelemek címzettjeit adja vissza.
     *
     * @return list<string>
     */
    private function loggedFailedRecipients(): array
    {
        return array_values(array_unique($this->processedQueueRecipients(MailQueue::STATUS_FAILED)));
    }

    /**
     * A levélsor feldolgozása, majd a megadott állapotú sorelemek címzettjei.
     *
     * Ismételt hívásnál a már végállapotú sorelemek nem kerülnek újra
     * küldésre, ezért a két segédmetódus tetszőleges sorrendben hívható.
     *
     * @return list<string>
     */
    private function processedQueueRecipients(string $status): array
    {
        $queue = new MailQueueService($this->db, $this->mailer, $this->service->finalize(...));

        do {
            $result = $queue->processBatch(100, 3600);
        } while ($result['sent'] + $result['failed'] > 0);

        $stmt = $this->db->prepare('SELECT recipient FROM mail_queue WHERE status = ?');
        $stmt->execute([$status]);

        return array_values($stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * Az esedékes nevezésindítási értesítések előjegyzése.
     *
     * @return array<array<string, mixed>>
     */
    private function runDueRegistrationOpenNotices(): array
    {
        return $this->service->enqueueDueRegistrationOpenNotices();
    }

    /**
     * @param list<string> $members
     */
    private function assertEachMemberOnce(array $members): void
    {
        $recipients = $this->deliveredOrQueuedRecipients();
        $sortedRecipients = $recipients;
        sort($sortedRecipients);
        $sortedMembers = $members;
        sort($sortedMembers);

        $this->assertSame(
            $sortedMembers,
            $sortedRecipients,
            'Nem minden tag kapott pontosan egy levelet: ' . implode(', ', $recipients)
        );
    }

    private function countNotifications(string $competitionId, ?string $kind = null): int
    {
        $sql = 'SELECT COUNT(*) FROM competition_notifications WHERE competition_id = ?';
        $params = [$competitionId];
        if ($kind !== null) {
            $sql .= ' AND kind = ?';
            $params[] = $kind;
        }

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return (int) $stmt->fetchColumn();
    }

    private function tableExists(string $table): bool
    {
        $stmt = $this->db->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ?");
        $stmt->execute([$table]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * @return list<string> a tagok címei
     */
    private function seedMembers(int $count): array
    {
        $stmt = $this->db->prepare(
            'INSERT INTO users (id, name, email, phone, password_hash) VALUES (?, ?, ?, ?, ?)'
        );

        $emails = [];
        for ($i = 1; $i <= $count; $i++) {
            $email = sprintf('tag%03d@example.com', $i);
            $stmt->execute([sprintf('user-%03d', $i), sprintf('Tag %03d', $i), $email, '+36301234567', 'hash']);
            $emails[] = $email;
        }

        return $emails;
    }

    private function insertSentNotification(string $competitionId, string $kind): void
    {
        $this->db->prepare(
            'INSERT INTO competition_notifications (id, competition_id, kind, recipient_count, failed_count)
             VALUES (?, ?, ?, 2, 0)'
        )->execute(['notif-' . bin2hex(random_bytes(4)), $competitionId, $kind]);
    }

    /**
     * @return array<string, mixed>
     */
    private function createCompetition(string $name, ?string $opensAt = null, ?string $deadline = null): array
    {
        $competition = [
            'id' => 'comp-' . bin2hex(random_bytes(4)),
            'name' => $name,
            'date' => date('Y-m-d H:i:s', strtotime('+14 days')),
            'venue' => 'Klubhelyiség',
            'registration_opens_at' => $opensAt,
            'registration_deadline' => $deadline ?? date('Y-m-d H:i:s', strtotime('+7 days')),
        ];

        $this->db->prepare(
            'INSERT INTO competitions (id, name, date, venue, registration_opens_at, registration_deadline)
             VALUES (:id, :name, :date, :venue, :registration_opens_at, :registration_deadline)'
        )->execute($competition);

        return $competition;
    }
}
