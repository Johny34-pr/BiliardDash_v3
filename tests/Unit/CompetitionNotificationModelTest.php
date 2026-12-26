<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\CompetitionNotification;
use App\Models\MailQueue;
use Tests\TestCase;

/**
 * Az értesítésnapló modell: foglalás 'queued' állapottal, sikertelen
 * értesítés újrafoglalása, lezárás és az állapotlekérdezések.
 *
 * **Validates: Requirements 2.7, 2.8, 3.1, 3.2, 3.6**
 */
class CompetitionNotificationModelTest extends TestCase
{
    private CompetitionNotification $model;

    protected function setUp(): void
    {
        parent::setUp();

        // A findDueForRegistrationOpen() MySQL NOW()-t használ
        $this->db->sqliteCreateFunction('NOW', static fn (): string => date('Y-m-d H:i:s'));

        $this->model = new CompetitionNotification($this->db);
    }

    public function testClaimInsertsQueuedRowAndBlocksSecondClaim(): void
    {
        $competitionId = $this->createCompetition();

        $id = $this->model->claim($competitionId, CompetitionNotification::KIND_ANNOUNCED);

        $this->assertIsString($id);
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $id);

        $row = $this->fetchRow($id);
        $this->assertSame(CompetitionNotification::STATUS_QUEUED, $row['status']);
        $this->assertNull($row['sent_at']);

        $this->assertNull($this->model->claim($competitionId, CompetitionNotification::KIND_ANNOUNCED));

        // A másik fajta független
        $this->assertIsString($this->model->claim($competitionId, CompetitionNotification::KIND_REGISTRATION_OPEN));
    }

    public function testSentNotificationCannotBeClaimedAgain(): void
    {
        $competitionId = $this->createCompetition();
        $id = $this->model->claim($competitionId, CompetitionNotification::KIND_ANNOUNCED);
        $this->model->finalize($id, 3, 1, 'Hibás postafiók', '2026-01-01 12:00:00');

        $this->assertNull($this->model->claim($competitionId, CompetitionNotification::KIND_ANNOUNCED));
        $this->assertSame(CompetitionNotification::STATUS_SENT, $this->fetchRow($id)['status']);
    }

    public function testFailedNotificationIsReclaimedWithOldQueueItemsRemoved(): void
    {
        $competitionId = $this->createCompetition();
        $otherCompetitionId = $this->createCompetition();
        $kind = CompetitionNotification::KIND_ANNOUNCED;

        $id = $this->model->claim($competitionId, $kind);
        $otherId = $this->model->claim($otherCompetitionId, $kind);
        $this->model->markQueued($id, 2);
        $this->enqueue($id, 'a@example.com');
        $this->enqueue($id, 'b@example.com');
        $this->enqueue($otherId, 'c@example.com');
        $this->model->finalize($id, 0, 2, 'SMTP hiba', '2026-01-01 12:00:00');

        $reclaimed = $this->model->claim($competitionId, $kind);

        $this->assertSame($id, $reclaimed);

        $row = $this->fetchRow($id);
        $this->assertSame(CompetitionNotification::STATUS_QUEUED, $row['status']);
        $this->assertNull($row['last_error']);
        $this->assertNull($row['sent_at']);
        $this->assertSame(0, (int) $row['queued_count']);
        $this->assertSame(0, (int) $row['recipient_count']);
        $this->assertSame(0, (int) $row['failed_count']);

        // Csak a saját sorelemei törlődtek
        $this->assertSame(0, $this->countQueueItems($id));
        $this->assertSame(1, $this->countQueueItems($otherId));

        // Az újrafoglalt értesítés már nem foglalható újra
        $this->assertNull($this->model->claim($competitionId, $kind));
        $this->assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM competition_notifications WHERE competition_id = ' . $this->db->quote($competitionId))->fetchColumn());
    }

    public function testFinalizeSetsStatusFromSentCount(): void
    {
        $sentId = $this->model->claim($this->createCompetition(), CompetitionNotification::KIND_ANNOUNCED);
        $failedId = $this->model->claim($this->createCompetition(), CompetitionNotification::KIND_ANNOUNCED);

        $this->assertTrue($this->model->finalize($sentId, 4, 1, null, '2026-02-03 04:05:06'));
        $this->assertTrue($this->model->finalize($failedId, 0, 3, 'Kapcsolódás sikertelen', '2026-02-03 04:05:07'));

        $sent = $this->fetchRow($sentId);
        $this->assertSame(CompetitionNotification::STATUS_SENT, $sent['status']);
        $this->assertSame(4, (int) $sent['recipient_count']);
        $this->assertSame(1, (int) $sent['failed_count']);
        $this->assertNull($sent['last_error']);
        $this->assertSame('2026-02-03 04:05:06', $sent['sent_at']);

        $failed = $this->fetchRow($failedId);
        $this->assertSame(CompetitionNotification::STATUS_FAILED, $failed['status']);
        $this->assertSame(0, (int) $failed['recipient_count']);
        $this->assertSame(3, (int) $failed['failed_count']);
        $this->assertSame('Kapcsolódás sikertelen', $failed['last_error']);
    }

    public function testRecordResultMarksSynchronousSendAsSent(): void
    {
        $id = $this->model->claim($this->createCompetition(), CompetitionNotification::KIND_ANNOUNCED);

        $this->model->recordResult($id, 5, 0);

        $row = $this->fetchRow($id);
        $this->assertSame(CompetitionNotification::STATUS_SENT, $row['status']);
        $this->assertSame(5, (int) $row['recipient_count']);
        $this->assertNotNull($row['sent_at']);
    }

    public function testStatusQueriesReturnStatusAndCounts(): void
    {
        $competitionId = $this->createCompetition();
        $otherCompetitionId = $this->createCompetition();
        $announcedId = $this->model->claim($competitionId, CompetitionNotification::KIND_ANNOUNCED);
        $this->model->markQueued($announcedId, 7);
        $openId = $this->model->claim($competitionId, CompetitionNotification::KIND_REGISTRATION_OPEN);
        $this->model->finalize($openId, 0, 2, 'SMTP hiba', '2026-01-01 12:00:00');

        $expectedAnnounced = [
            'id' => $announcedId,
            'status' => CompetitionNotification::STATUS_QUEUED,
            'queued_count' => 7,
            'recipient_count' => 0,
            'failed_count' => 0,
            'last_error' => null,
            'sent_at' => null,
        ];
        $expectedOpen = [
            'id' => $openId,
            'status' => CompetitionNotification::STATUS_FAILED,
            'queued_count' => 0,
            'recipient_count' => 0,
            'failed_count' => 2,
            'last_error' => 'SMTP hiba',
            'sent_at' => '2026-01-01 12:00:00',
        ];

        $byCompetition = $this->model->findByCompetition($competitionId);
        $this->assertSame($expectedAnnounced, $byCompetition[CompetitionNotification::KIND_ANNOUNCED]);
        $this->assertSame($expectedOpen, $byCompetition[CompetitionNotification::KIND_REGISTRATION_OPEN]);

        $kinds = $this->model->findKindsByCompetitions([$competitionId, $otherCompetitionId]);
        $this->assertSame([$competitionId], array_keys($kinds));
        $this->assertSame($expectedAnnounced, $kinds[$competitionId][CompetitionNotification::KIND_ANNOUNCED]);
        $this->assertSame($expectedOpen, $kinds[$competitionId][CompetitionNotification::KIND_REGISTRATION_OPEN]);

        $this->assertSame([], $this->model->findKindsByCompetitions([]));
        $this->assertSame([], $this->model->findByCompetition($otherCompetitionId));
    }

    public function testDueRegistrationOpenExcludesNotificationInAnyState(): void
    {
        $opened = date('Y-m-d H:i:s', strtotime('-1 hour'));
        $due = $this->createCompetition($opened);
        $queued = $this->createCompetition($opened);
        $failed = $this->createCompetition($opened);
        $kind = CompetitionNotification::KIND_REGISTRATION_OPEN;

        $this->model->claim($queued, $kind);
        $failedId = $this->model->claim($failed, $kind);
        $this->model->finalize($failedId, 0, 1, 'SMTP hiba', date('Y-m-d H:i:s'));

        $this->assertSame([$due], array_column($this->model->findDueForRegistrationOpen(), 'id'));
    }

    // ------------------------------------------------------------------

    private function createCompetition(?string $opensAt = null): string
    {
        $id = 'comp-' . bin2hex(random_bytes(4));

        $this->db->prepare(
            'INSERT INTO competitions (id, name, date, venue, registration_opens_at, registration_deadline)
             VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([
            $id,
            'Kupa ' . $id,
            date('Y-m-d H:i:s', strtotime('+14 days')),
            'Klubhelyiség',
            $opensAt,
            date('Y-m-d H:i:s', strtotime('+7 days')),
        ]);

        return $id;
    }

    private function enqueue(string $notificationId, string $recipient): void
    {
        (new MailQueue($this->db))->insertIgnoreDuplicate([
            'notification_id' => $notificationId,
            'dedupe_key' => 'n:' . $notificationId . ':' . $recipient,
            'recipient' => $recipient,
            'subject' => 'Tárgy',
            'html' => '<p>Levél</p>',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchRow(string $id): array
    {
        $stmt = $this->db->prepare('SELECT * FROM competition_notifications WHERE id = ?');
        $stmt->execute([$id]);

        return $stmt->fetch(\PDO::FETCH_ASSOC);
    }

    private function countQueueItems(string $notificationId): int
    {
        $stmt = $this->db->prepare('SELECT COUNT(*) FROM mail_queue WHERE notification_id = ?');
        $stmt->execute([$notificationId]);

        return (int) $stmt->fetchColumn();
    }
}
