<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\CompetitionNotification;
use App\Services\NotificationService;
use Tests\Support\FakeMailer;
use Tests\TestCase;

/**
 * A NotificationService előjegyzési útjának példatesztjei: eredmény,
 * kihagyás, adatbázishiba, lezárás és az állapotlekérdezés.
 *
 * **Validates: Requirements 2.1, 2.5, 2.7, 2.8, 3.2, 3.3**
 */
class NotificationServiceEnqueueTest extends TestCase
{
    private FakeMailer $mailer;
    private NotificationService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->db->sqliteCreateFunction('NOW', static fn (): string => date('Y-m-d H:i:s'));

        $this->mailer = new FakeMailer();
        $this->service = new NotificationService($this->db, $this->mailer);
    }

    public function testEnqueueReturnsQueuedCountAndSecondCallIsSkipped(): void
    {
        $this->seedMembers(3);
        $competition = $this->createCompetition();

        $first = $this->service->notifyAnnounced($competition);
        $second = $this->service->notifyAnnounced($competition);

        $this->assertSame(['queued' => 3, 'skipped' => false, 'reason' => null], $first);
        $this->assertSame(
            ['queued' => 0, 'skipped' => true, 'reason' => NotificationService::REASON_ALREADY_QUEUED],
            $second
        );
        $this->assertSame(0, $this->mailer->callCount());

        $row = $this->notificationRow($competition['id'], CompetitionNotification::KIND_ANNOUNCED);
        $this->assertSame('queued', $row['status']);
        $this->assertSame(3, (int) $row['queued_count']);
    }

    public function testNoMembersIsSkippedWithoutClaim(): void
    {
        $competition = $this->createCompetition();

        $result = $this->service->notifyRegistrationOpen($competition);

        $this->assertSame(
            ['queued' => 0, 'skipped' => true, 'reason' => NotificationService::REASON_NO_RECIPIENTS],
            $result
        );
        $this->assertNull($this->notificationRow($competition['id'], CompetitionNotification::KIND_REGISTRATION_OPEN));
    }

    public function testDatabaseErrorRollsBackReleasesClaimAndDoesNotThrow(): void
    {
        $this->seedMembers(2);
        $competition = $this->createCompetition();

        // Valódi adatbázishiba: a levélsor táblája nem létezik
        $this->db->exec('DROP TABLE mail_queue');

        // A várt hibanaplót ideiglenes fájlba irányítjuk
        $logFile = (string) tempnam(sys_get_temp_dir(), 'notif-err-');
        $previousLog = ini_set('error_log', $logFile);
        try {
            $result = $this->service->notifyAnnounced($competition);
        } finally {
            ini_set('error_log', $previousLog === false ? '' : $previousLog);
            @unlink($logFile);
        }

        $this->assertSame(
            ['queued' => 0, 'skipped' => false, 'reason' => NotificationService::REASON_ENQUEUE_FAILED],
            $result
        );
        $this->assertFalse($this->db->inTransaction());
        $this->assertNull($this->notificationRow($competition['id'], CompetitionNotification::KIND_ANNOUNCED));
        $this->assertSame(0, $this->mailer->callCount());
    }

    public function testFinalizeWaitsForPendingThenRecordsAllFailedWithLatestError(): void
    {
        $members = $this->seedMembers(2);
        foreach ($members as $email) {
            $this->mailer->failAddress($email, 'Postafiók nem létezik: ' . $email);
        }
        $competition = $this->createCompetition();
        $this->service->notifyAnnounced($competition);
        $id = $this->notificationRow($competition['id'], CompetitionNotification::KIND_ANNOUNCED)['id'];

        // Függő sorelemek mellett nincs lezárás
        $this->assertFalse($this->service->finalize($id));
        $this->assertSame('queued', $this->notificationRow($competition['id'], CompetitionNotification::KIND_ANNOUNCED)['status']);

        $this->service->getMailQueueService()->processBatch(10, 45);

        $row = $this->notificationRow($competition['id'], CompetitionNotification::KIND_ANNOUNCED);
        $this->assertSame('failed', $row['status']);
        $this->assertSame(0, (int) $row['recipient_count']);
        $this->assertSame(2, (int) $row['failed_count']);
        $this->assertStringStartsWith('Postafiók nem létezik: ', (string) $row['last_error']);
        $this->assertNotNull($row['sent_at']);

        // A sikertelen értesítés újra előjegyezhető
        $retry = $this->service->notifyAnnounced($competition);
        $this->assertSame(2, $retry['queued']);
        $this->assertFalse($retry['skipped']);
    }

    public function testGetStatusesReportsProgressWhileQueuedAndTotalsWhenSent(): void
    {
        $members = $this->seedMembers(3);
        $this->mailer->failAddress($members[0], 'Hibás cím');
        $competition = $this->createCompetition();
        $this->service->notifyAnnounced($competition);

        // Egy adag egy levéllel: részleges haladás
        $this->service->getMailQueueService()->processBatch(1, 45);
        $queued = $this->service->getStatuses([$competition['id']]);
        $status = $queued[$competition['id']][CompetitionNotification::KIND_ANNOUNCED];

        $this->assertSame(['status', 'queued', 'sent', 'failed', 'last_error'], array_keys($status));
        $this->assertSame('queued', $status['status']);
        $this->assertSame(3, $status['queued']);
        $this->assertSame(1, $status['sent'] + $status['failed'], 'Az első adag egy levelet dolgozott fel');
        $this->assertNull($status['last_error']);

        $this->service->getMailQueueService()->processBatch(10, 45);
        $sent = $this->service->getStatuses([$competition['id'], 'nincs-ilyen'])[$competition['id']];

        $this->assertSame(
            [CompetitionNotification::KIND_ANNOUNCED => [
                'status' => 'sent',
                'queued' => 3,
                'sent' => 2,
                'failed' => 1,
                'last_error' => null,
            ]],
            $sent
        );
    }

    public function testGetStatusesGroupsBothKindsPerCompetitionWithFailedReason(): void
    {
        $members = $this->seedMembers(2);
        $first = $this->createCompetition();
        $second = $this->createCompetition();
        $silent = $this->createCompetition();

        // Első verseny, versenykiírás: minden levél kimegy
        $this->service->notifyAnnounced($first);
        $this->service->getMailQueueService()->processBatch(10, 45);

        // Első verseny, nevezésindítás: minden levél végleg sikertelen
        foreach ($members as $email) {
            $this->mailer->failAddress($email, 'Kézbesítési hiba: ' . $email);
        }
        $this->service->notifyRegistrationOpen($first);
        $this->service->getMailQueueService()->processBatch(10, 45);

        // Második verseny: előjegyezve, még nem dolgozta fel a feldolgozó
        $this->service->notifyAnnounced($second);

        $statuses = $this->service->getStatuses([$first['id'], $second['id'], $silent['id']]);

        // Értesítés nélküli verseny nem kap kulcsot
        $this->assertEqualsCanonicalizing([$first['id'], $second['id']], array_keys($statuses));

        $this->assertSame(
            ['status' => 'sent', 'queued' => 2, 'sent' => 2, 'failed' => 0, 'last_error' => null],
            $statuses[$first['id']][CompetitionNotification::KIND_ANNOUNCED]
        );

        $failed = $statuses[$first['id']][CompetitionNotification::KIND_REGISTRATION_OPEN];
        $this->assertSame('failed', $failed['status']);
        $this->assertSame(2, $failed['queued']);
        $this->assertSame(0, $failed['sent']);
        $this->assertSame(2, $failed['failed']);
        $this->assertStringStartsWith('Kézbesítési hiba: ', (string) $failed['last_error']);

        $this->assertSame(
            [CompetitionNotification::KIND_ANNOUNCED => [
                'status' => 'queued',
                'queued' => 2,
                'sent' => 0,
                'failed' => 0,
                'last_error' => null,
            ]],
            $statuses[$second['id']]
        );
    }

    public function testGetStatusesWithEmptyInputReturnsEmptyArray(): void
    {
        $this->seedMembers(1);
        $this->service->notifyAnnounced($this->createCompetition());

        $this->assertSame([], $this->service->getStatuses([]));
    }

    /**
     * @return array<string, mixed>|null
     */
    private function notificationRow(string $competitionId, string $kind): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT * FROM competition_notifications WHERE competition_id = ? AND kind = ?'
        );
        $stmt->execute([$competitionId, $kind]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /**
     * @return list<string> a tagok címei, a beszúrás sorrendjében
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

    /**
     * @return array<string, mixed>
     */
    private function createCompetition(): array
    {
        $competition = [
            'id' => 'comp-' . bin2hex(random_bytes(4)),
            'name' => 'Teszt kupa',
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
