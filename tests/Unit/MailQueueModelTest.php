<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\MailQueue;
use PDOException;
use Tests\TestCase;

/**
 * A levélsor modell SQL műveletei SQLite-on.
 *
 * **Validates: Requirements 2.4, 2.6, 2.10, 3.1**
 */
class MailQueueModelTest extends TestCase
{
    private MailQueue $queue;

    protected function setUp(): void
    {
        parent::setUp();

        $this->queue = new MailQueue($this->db);
    }

    public function testInsertIgnoreDuplicateReturnsFalseForSameDedupeKey(): void
    {
        $this->assertTrue($this->queue->insertIgnoreDuplicate($this->row('r:1', 'a@example.com')));
        $this->assertFalse($this->queue->insertIgnoreDuplicate($this->row('r:1', 'b@example.com')));

        $this->assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM mail_queue')->fetchColumn());
        $stored = $this->db->query('SELECT * FROM mail_queue')->fetch();
        $this->assertSame('a@example.com', $stored['recipient']);
        $this->assertSame(MailQueue::STATUS_PENDING, $stored['status']);
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $stored['id']);
    }

    public function testInsertRethrowsForeignKeyViolation(): void
    {
        $row = $this->row('n:missing:a@example.com', 'a@example.com');
        $row['notification_id'] = 'nem-letezo-ertesites';

        $this->expectException(PDOException::class);
        $this->queue->insertIgnoreDuplicate($row);
    }

    public function testClaimNextLocksOldestPendingUpToLimit(): void
    {
        $this->queue->insertIgnoreDuplicate($this->row('k3', 'c@example.com', '2026-01-01 10:00:03'));
        $this->queue->insertIgnoreDuplicate($this->row('k1', 'a@example.com', '2026-01-01 10:00:01'));
        $this->queue->insertIgnoreDuplicate($this->row('k2', 'b@example.com', '2026-01-01 10:00:02'));

        $claimed = $this->queue->claimNext(2, '2026-01-01 11:00:00');

        $this->assertSame(['a@example.com', 'b@example.com'], array_column($claimed, 'recipient'));
        $this->assertSame(['sending', 'sending'], array_column($claimed, 'status'));
        $this->assertSame('Tárgy', $claimed[0]['subject']);
        $this->assertSame('<p>Levél</p>', $claimed[0]['html']);

        $this->assertSame(
            ['a@example.com' => 'sending', 'b@example.com' => 'sending', 'c@example.com' => 'pending'],
            $this->statuses()
        );
        $this->assertSame(
            '2026-01-01 11:00:00',
            $this->db->query("SELECT locked_at FROM mail_queue WHERE recipient = 'a@example.com'")->fetchColumn()
        );
        $this->assertSame([], $this->queue->claimNext(0, '2026-01-01 11:00:00'));
    }

    public function testConsecutiveClaimsNeverReturnTheSameItem(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->queue->insertIgnoreDuplicate($this->row('k' . $i, "u{$i}@example.com"));
        }

        $first = array_column($this->queue->claimNext(3, '2026-01-01 11:00:00'), 'id');
        $second = array_column($this->queue->claimNext(3, '2026-01-01 11:00:01'), 'id');
        $third = $this->queue->claimNext(3, '2026-01-01 11:00:02');

        $this->assertCount(3, $first);
        $this->assertCount(2, $second);
        $this->assertSame([], array_intersect($first, $second));
        $this->assertSame([], $third);

        // A két zárolás együtt pontosan a teljes sort fedi le
        $all = $this->db->query('SELECT id FROM mail_queue')->fetchAll(\PDO::FETCH_COLUMN);
        $claimed = array_merge($first, $second);
        sort($all);
        sort($claimed);
        $this->assertSame($all, $claimed);
        $this->assertSame(['sending'], array_values(array_unique($this->statuses())));
    }

    public function testMarkSentAndMarkFailed(): void
    {
        $this->queue->insertIgnoreDuplicate($this->row('k1', 'a@example.com', '2026-01-01 10:00:01'));
        $this->queue->insertIgnoreDuplicate($this->row('k2', 'b@example.com', '2026-01-01 10:00:02'));
        [$a, $b] = $this->queue->claimNext(2, '2026-01-01 11:00:00');

        $this->queue->markSent($a['id'], '2026-01-01 11:00:05');
        $this->queue->markFailed($b['id'], 'SMTP hiba');

        $rows = $this->db->query('SELECT recipient, status, sent_at, last_error FROM mail_queue ORDER BY recipient')->fetchAll();
        $this->assertSame(['sent', '2026-01-01 11:00:05', null], [$rows[0]['status'], $rows[0]['sent_at'], $rows[0]['last_error']]);
        $this->assertSame(['failed', null, 'SMTP hiba'], [$rows[1]['status'], $rows[1]['sent_at'], $rows[1]['last_error']]);
    }

    public function testReleaseToPendingOnlyResetsSendingItems(): void
    {
        $this->queue->insertIgnoreDuplicate($this->row('k1', 'a@example.com', '2026-01-01 10:00:01'));
        $this->queue->insertIgnoreDuplicate($this->row('k2', 'b@example.com', '2026-01-01 10:00:02'));
        $this->queue->insertIgnoreDuplicate($this->row('k3', 'c@example.com', '2026-01-01 10:00:03'));
        [$a, $b, $c] = $this->queue->claimNext(3, '2026-01-01 11:00:00');
        $this->queue->markSent($a['id'], '2026-01-01 11:00:01');

        $this->assertSame(2, $this->queue->releaseToPending([$a['id'], $b['id'], $c['id']]));
        $this->assertSame(0, $this->queue->releaseToPending($b['id']));
        $this->assertSame(0, $this->queue->releaseToPending([]));

        $this->assertSame(
            ['a@example.com' => 'sent', 'b@example.com' => 'pending', 'c@example.com' => 'pending'],
            $this->statuses()
        );
        $this->assertNull(
            $this->db->query("SELECT locked_at FROM mail_queue WHERE recipient = 'b@example.com'")->fetchColumn()
        );

        // A visszaállított elem újra zárolható
        $this->assertCount(2, $this->queue->claimNext(5, '2026-01-01 11:01:00'));
    }

    public function testFailStaleFailsOnlyOldLocksAndReturnsNotificationIds(): void
    {
        $notificationId = $this->createNotification();

        $old = $this->row('n:1', 'old@example.com', '2026-01-01 10:00:00');
        $old['notification_id'] = $notificationId;
        $fresh = $this->row('n:2', 'fresh@example.com', '2026-01-01 10:00:01');
        $fresh['notification_id'] = $notificationId;
        $this->queue->insertIgnoreDuplicate($old);
        $this->queue->insertIgnoreDuplicate($fresh);
        $this->queue->insertIgnoreDuplicate($this->row('r:1', 'confirm@example.com', '2026-01-01 10:00:02'));
        $this->queue->insertIgnoreDuplicate($this->row('r:2', 'waiting@example.com', '2026-01-01 10:00:03'));

        $this->queue->claimNext(1, '2026-01-01 10:00:00');  // old
        $this->queue->claimNext(1, '2026-01-01 10:30:00');  // fresh
        $this->queue->claimNext(1, '2026-01-01 10:00:00');  // confirm

        $affected = $this->queue->failStale('2026-01-01 10:20:00', $count);

        $this->assertSame([$notificationId], $affected);
        $this->assertSame(2, $count);
        $this->assertSame(
            [
                'confirm@example.com' => 'failed',
                'fresh@example.com' => 'sending',
                'old@example.com' => 'failed',
                'waiting@example.com' => 'pending',
            ],
            $this->statuses()
        );
        $this->assertSame(
            MailQueue::STALE_ERROR,
            $this->db->query("SELECT last_error FROM mail_queue WHERE recipient = 'old@example.com'")->fetchColumn()
        );
        $this->assertSame('A küldés kimenetele ismeretlen (a feldolgozó megszakadt)', MailQueue::STALE_ERROR);

        // Másodszor már nincs mit lezárni
        $this->assertSame([], $this->queue->failStale('2026-01-01 10:20:00', $count));
        $this->assertSame(0, $count);
    }

    public function testCountsProgressAndOldestPending(): void
    {
        $this->assertNull($this->queue->oldestPendingCreatedAt());

        $n1 = $this->createNotification('c1');
        $n2 = $this->createNotification('c2');

        foreach (['a', 'b', 'c'] as $i => $name) {
            $row = $this->row("n:{$n1}:{$name}", "{$name}@example.com", '2026-01-01 10:00:0' . $i);
            $row['notification_id'] = $n1;
            $this->queue->insertIgnoreDuplicate($row);
        }

        [$a, $b] = $this->queue->claimNext(2, '2026-01-01 11:00:00');
        $this->queue->markSent($a['id'], '2026-01-01 11:00:01');

        $this->assertSame(['pending' => 1, 'sending' => 1, 'sent' => 1, 'failed' => 0], $this->queue->countByStatus($n1));
        $this->assertSame(
            [
                $n1 => ['pending' => 1, 'sending' => 1, 'sent' => 1, 'failed' => 0],
                $n2 => ['pending' => 0, 'sending' => 0, 'sent' => 0, 'failed' => 0],
            ],
            $this->queue->progressByNotifications([$n1, $n2])
        );
        $this->assertSame([], $this->queue->progressByNotifications([]));
        $this->assertSame('2026-01-01 10:00:02', $this->queue->oldestPendingCreatedAt());
    }

    /**
     * @return array{dedupe_key:string, recipient:string, subject:string, html:string, created_at:string}
     */
    private function row(string $dedupeKey, string $recipient, string $createdAt = '2026-01-01 10:00:00'): array
    {
        return [
            'dedupe_key' => $dedupeKey,
            'recipient' => $recipient,
            'subject' => 'Tárgy',
            'html' => '<p>Levél</p>',
            'created_at' => $createdAt,
        ];
    }

    /**
     * @return array<string, string> címzett => állapot, címzett szerint rendezve
     */
    private function statuses(): array
    {
        $rows = $this->db->query('SELECT recipient, status FROM mail_queue ORDER BY recipient')->fetchAll();

        return array_column($rows, 'status', 'recipient');
    }

    private function createNotification(string $competitionId = 'c1'): string
    {
        $this->db->prepare(
            "INSERT INTO competitions (id, name, date, venue, registration_deadline)
             VALUES (?, 'Kupa', '2026-02-01 10:00:00', 'Okány', '2026-01-25 23:59:59')"
        )->execute([$competitionId]);

        $id = 'notif-' . $competitionId;
        $this->db->prepare(
            "INSERT INTO competition_notifications (id, competition_id, kind, status)
             VALUES (?, ?, 'announced', 'queued')"
        )->execute([$id, $competitionId]);

        return $id;
    }
}
