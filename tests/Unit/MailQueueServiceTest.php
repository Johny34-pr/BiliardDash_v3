<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\MailQueue;
use App\Services\MailQueueService;
use InvalidArgumentException;
use PDOException;
use Tests\Support\FakeMailer;
use Tests\TestCase;

/**
 * A levélsor szolgáltatás: előjegyzés és adagonkénti kiküldés.
 *
 * **Validates: Requirements 2.4, 2.6, 3.1, 3.4, 3.9**
 */
class MailQueueServiceTest extends TestCase
{
    /** A tesztóra: kezdetben 2026-01-01 12:00:00 helyi idő szerint */
    private float $now = 0.0;

    /** @var list<string> */
    private array $finalized = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->now = (float) strtotime('2026-01-01 12:00:00');
        $this->finalized = [];
    }

    public function testEnqueueManyDedupesAddressesAndUsesNotificationKey(): void
    {
        $notificationId = $this->createNotification();
        $service = $this->service(new FakeMailer());

        $count = $service->enqueueMany(
            $notificationId,
            ['a@example.com', ' A@Example.com ', '', '   ', 'b@example.com', 'b@example.com'],
            'Tárgy',
            '<p>Levél</p>'
        );

        $this->assertSame(2, $count);

        $rows = $this->db->query('SELECT * FROM mail_queue ORDER BY recipient')->fetchAll();
        $this->assertSame(['a@example.com', 'b@example.com'], array_column($rows, 'recipient'));
        $this->assertSame(
            ["n:{$notificationId}:a@example.com", "n:{$notificationId}:b@example.com"],
            array_column($rows, 'dedupe_key')
        );
        $this->assertSame([$notificationId, $notificationId], array_column($rows, 'notification_id'));
        $this->assertSame(['pending', 'pending'], array_column($rows, 'status'));
        $this->assertSame('Tárgy', $rows[0]['subject']);
        $this->assertSame('<p>Levél</p>', $rows[0]['html']);
        $this->assertFalse($this->db->inTransaction());

        // Ismételt hívás: semmi új, a meglévő sorok maradnak
        $this->assertSame(1, $service->enqueueMany($notificationId, ['B@example.com', 'c@example.com'], 'Tárgy', '<p>Levél</p>'));
        $this->assertSame(3, $this->countRows());
        $this->assertSame(0, $service->enqueueMany($notificationId, [], 'Tárgy', '<p>Levél</p>'));
    }

    public function testEnqueueManyJoinsOuterTransaction(): void
    {
        $notificationId = $this->createNotification();
        $service = $this->service(new FakeMailer());

        $this->db->beginTransaction();
        $this->assertSame(2, $service->enqueueMany($notificationId, ['a@example.com', 'b@example.com'], 'T', 'H'));
        $this->assertTrue($this->db->inTransaction(), 'A külső tranzakciót nem zárhatja le');
        $this->db->rollBack();

        $this->assertSame(0, $this->countRows());
    }

    public function testEnqueueManyRollsBackOnDatabaseError(): void
    {
        $service = $this->service(new FakeMailer());

        try {
            // Nem létező értesítés: az idegen kulcs miatt az első beszúrás bukik
            $service->enqueueMany('nem-letezo', ['a@example.com', 'b@example.com'], 'T', 'H');
            $this->fail('Kivételt vártunk');
        } catch (PDOException) {
        }

        $this->assertFalse($this->db->inTransaction());
        $this->assertSame(0, $this->countRows());
    }

    public function testEnqueueOneUsesCallerKey(): void
    {
        $service = $this->service(new FakeMailer());

        $this->assertTrue($service->enqueueOne('r:reg-1', ' nevezo@example.com ', 'Visszaigazolás', '<p>OK</p>'));
        $this->assertFalse($service->enqueueOne('r:reg-1', 'mas@example.com', 'Visszaigazolás', '<p>OK</p>'));

        $row = $this->db->query('SELECT * FROM mail_queue')->fetch();
        $this->assertSame('r:reg-1', $row['dedupe_key']);
        $this->assertSame('nevezo@example.com', $row['recipient']);
        $this->assertNull($row['notification_id']);
        $this->assertSame('2026-01-01 12:00:00', $row['created_at']);
        $this->assertSame(1, $this->countRows());

        $this->expectException(InvalidArgumentException::class);
        $service->enqueueOne('r:reg-2', '  ', 'T', 'H');
    }

    public function testProcessBatchSendsRecordsResultsAndFinalizes(): void
    {
        $notificationId = $this->createNotification();
        $mailer = new FakeMailer(['rossz@example.com' => 'SMTP Error: címzett elutasítva']);
        $service = $this->service($mailer);

        $service->enqueueMany($notificationId, ['jo@example.com', 'rossz@example.com', 'masik@example.com'], 'Tárgy', '<p>Levél</p>');
        $service->enqueueOne('r:reg-1', 'nevezo@example.com', 'Visszaigazolás', '<p>OK</p>');

        $this->now += 5;
        $result = $service->processBatch(10, 45);

        $this->assertSame(['sent' => 3, 'failed' => 1, 'stale' => 0, 'released' => 0], $result);
        $this->assertSame(4, $mailer->callCount());
        $calls = array_column($mailer->getCalls(), null, 'to');
        $this->assertSame(['subject' => 'Tárgy', 'html' => '<p>Levél</p>'], array_intersect_key($calls['jo@example.com'], ['subject' => 1, 'html' => 1]));
        $this->assertSame('Visszaigazolás', $calls['nevezo@example.com']['subject']);

        $rows = $this->rowsByRecipient();
        $this->assertSame('sent', $rows['jo@example.com']['status']);
        $this->assertSame('2026-01-01 12:00:05', $rows['jo@example.com']['sent_at']);
        $this->assertSame('failed', $rows['rossz@example.com']['status']);
        $this->assertSame('SMTP Error: címzett elutasítva', $rows['rossz@example.com']['last_error']);
        $this->assertSame('sent', $rows['masik@example.com']['status']);
        $this->assertSame('sent', $rows['nevezo@example.com']['status']);

        // Egyszer, csak az értesítéshez tartozó azonosítóval
        $this->assertSame([$notificationId], $this->finalized);

        // Üres sor: nincs küldés, nincs lezárás
        $this->finalized = [];
        $this->assertSame(['sent' => 0, 'failed' => 0, 'stale' => 0, 'released' => 0], $service->processBatch(10, 45));
        $this->assertSame(4, $mailer->callCount());
        $this->assertSame([], $this->finalized);
    }

    public function testProcessBatchRespectsLimitAndContinuesNextRun(): void
    {
        $notificationId = $this->createNotification();
        $mailer = new FakeMailer();
        $service = $this->service($mailer);

        $service->enqueueMany($notificationId, ['a@x.hu', 'b@x.hu', 'c@x.hu', 'd@x.hu', 'e@x.hu'], 'T', 'H');

        $this->assertSame(2, $service->processBatch(2, 45)['sent']);
        $this->assertSame(2, $mailer->callCount());
        $this->assertSame(2, $service->processBatch(2, 45)['sent']);
        $this->assertSame(1, $service->processBatch(2, 45)['sent']);

        $recipients = $mailer->recipients();
        sort($recipients);
        $this->assertSame(['a@x.hu', 'b@x.hu', 'c@x.hu', 'd@x.hu', 'e@x.hu'], $recipients);
        $this->assertSame(['sent'], array_values(array_unique(array_column($this->rowsByRecipient(), 'status'))));
    }

    public function testProcessBatchFailsStaleItemsWithoutResending(): void
    {
        $notificationId = $this->createNotification();
        $mailer = new FakeMailer();
        $service = $this->service($mailer);

        $service->enqueueMany($notificationId, ['regi@example.com', 'friss@example.com'], 'T', 'H');
        $service->enqueueOne('r:reg-1', 'nevezo@example.com', 'V', 'H');
        $this->lock('regi@example.com', '2026-01-01 11:49:59');   // 10 percnél régebbi
        $this->lock('friss@example.com', '2026-01-01 11:55:00');  // még fut
        $this->lock('nevezo@example.com', '2026-01-01 11:00:00'); // visszaigazolás, beragadt

        $result = $service->processBatch(10, 45);

        $this->assertSame(['sent' => 0, 'failed' => 0, 'stale' => 2, 'released' => 0], $result);
        $this->assertSame(0, $mailer->callCount());

        $rows = $this->rowsByRecipient();
        $this->assertSame('failed', $rows['regi@example.com']['status']);
        $this->assertSame(MailQueue::STALE_ERROR, $rows['regi@example.com']['last_error']);
        $this->assertSame('failed', $rows['nevezo@example.com']['status']);
        $this->assertSame('sending', $rows['friss@example.com']['status']);
        $this->assertSame([$notificationId], $this->finalized);
    }

    public function testProcessBatchReleasesClaimedItemsWhenTimeBudgetExpires(): void
    {
        $notificationId = $this->createNotification();
        $mailer = new class extends FakeMailer {
            /** @var callable */
            public $onSend;

            public function send(string $to, string $subject, string $html): bool
            {
                $result = parent::send($to, $subject, $html);
                ($this->onSend)();

                return $result;
            }
        };
        // Minden küldés 20 másodpercig tart
        $mailer->onSend = function (): void {
            $this->now += 20;
        };
        $service = $this->service($mailer);

        $service->enqueueMany($notificationId, ['a@x.hu', 'b@x.hu', 'c@x.hu', 'd@x.hu'], 'T', 'H');

        // 0 s és 20 s: küld; 40 s: még küld (40 < 45); 60 s: megáll
        $result = $service->processBatch(4, 45);

        $this->assertSame(['sent' => 3, 'failed' => 0, 'stale' => 0, 'released' => 1], $result);
        $this->assertSame(3, $mailer->callCount());

        $statuses = array_count_values(array_column($this->rowsByRecipient(), 'status'));
        $this->assertSame(['pending' => 1, 'sent' => 3], $this->sorted($statuses));
        $released = $this->db->query("SELECT * FROM mail_queue WHERE status = 'pending'")->fetch();
        $this->assertNull($released['locked_at']);
        $this->assertNull($released['sent_at']);
        $this->assertNull($released['last_error']);
        $this->assertNotContains($released['recipient'], $mailer->recipients(), 'A visszaállított elem nem ment ki');
        $this->assertSame([$notificationId], $this->finalized);

        // Lejárt időkeret: nem zárol semmit
        $this->assertSame(['sent' => 0, 'failed' => 0, 'stale' => 0, 'released' => 0], $service->processBatch(4, 0));
        $this->assertSame(3, $mailer->callCount());
        $this->assertSame('pending', $this->rowsByRecipient()[$released['recipient']]['status']);

        // A következő futás elküldi a maradékot, és csak azt
        $this->assertSame(1, $service->processBatch(4, 45)['sent']);
        $this->assertSame(4, $mailer->callCount());
        $this->assertSame($released['recipient'], $mailer->recipients()[3]);
        $this->assertSame(4, count(array_unique($mailer->recipients())));
    }

    public function testFinalizerFailureDoesNotBreakBatch(): void
    {
        $n1 = $this->createNotification('c1');
        $n2 = $this->createNotification('c2');
        $service = $this->service(new FakeMailer());
        $service->setFinalizer(function (string $id) use ($n1): void {
            if ($id === $n1) {
                throw new \RuntimeException('lezárási hiba');
            }
            $this->finalized[] = $id;
        });

        $service->enqueueMany($n1, ['a@x.hu'], 'T', 'H');
        $service->enqueueMany($n2, ['b@x.hu'], 'T', 'H');

        $logged = ini_set('error_log', \PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null');
        try {
            $result = $service->processBatch(10, 45);
        } finally {
            ini_set('error_log', (string) $logged);
        }

        $this->assertSame(2, $result['sent']);
        $this->assertSame([$n2], $this->finalized);
    }

    private function service(FakeMailer $mailer): MailQueueService
    {
        return new MailQueueService(
            $this->db,
            $mailer,
            function (string $notificationId): void {
                $this->finalized[] = $notificationId;
            },
            fn (): float => $this->now
        );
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

    private function lock(string $recipient, string $lockedAt): void
    {
        $this->db->prepare(
            "UPDATE mail_queue SET status = 'sending', locked_at = ? WHERE recipient = ?"
        )->execute([$lockedAt, $recipient]);
    }

    private function countRows(): int
    {
        return (int) $this->db->query('SELECT COUNT(*) FROM mail_queue')->fetchColumn();
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function rowsByRecipient(): array
    {
        $rows = $this->db->query('SELECT * FROM mail_queue ORDER BY recipient')->fetchAll();

        return array_column($rows, null, 'recipient');
    }

    /**
     * @param array<string, int> $values
     * @return array<string, int>
     */
    private function sorted(array $values): array
    {
        ksort($values);

        return $values;
    }
}
