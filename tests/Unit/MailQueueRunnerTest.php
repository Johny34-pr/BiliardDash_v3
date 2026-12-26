<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\MailQueueRunner;
use App\Services\NotificationService;
use InvalidArgumentException;
use Tests\Support\FakeMailer;
use Tests\TestCase;

/**
 * A háttérfeldolgozó egy futása (tools/process-mail-queue.php magja):
 * zárolás, előjegyzés, egy adag, összegzés és kilépési kód.
 *
 * **Validates: Requirements 2.3, 2.4, 2.6, 3.1**
 */
class MailQueueRunnerTest extends TestCase
{
    private string $tempDir;
    private string $lockPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->db->sqliteCreateFunction('NOW', static fn (): string => date('Y-m-d H:i:s'));

        // A zárfájl könyvtára még nem létezik: a futásnak kell létrehoznia
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mq-runner-' . bin2hex(random_bytes(4));
        $this->lockPath = $this->tempDir . DIRECTORY_SEPARATOR . 'locks' . DIRECTORY_SEPARATOR . 'mail-queue.lock';
    }

    protected function tearDown(): void
    {
        if (is_file($this->lockPath)) {
            unlink($this->lockPath);
        }
        foreach ([dirname($this->lockPath), $this->tempDir] as $dir) {
            if (is_dir($dir)) {
                rmdir($dir);
            }
        }

        parent::tearDown();
    }

    public function testRunEnqueuesDueNoticesSendsOneBatchAndReleasesLock(): void
    {
        $this->seedMembers(5);
        $this->createDueCompetition('Tavaszi kupa');
        $mailer = new FakeMailer();
        $runner = new MailQueueRunner(new NotificationService($this->db, $mailer), $this->lockPath, 3, 45);

        $first = $runner->run();

        $this->assertSame(
            [
                'ran' => true,
                'queued' => [['competition' => 'Tavaszi kupa', 'queued' => 5]],
                'sent' => 3, 'failed' => 0, 'stale' => 0, 'released' => 0,
            ],
            $first
        );
        $this->assertSame(3, $mailer->callCount());
        $this->assertFileExists($this->lockPath);
        $this->assertSame(MailQueueRunner::EXIT_OK, MailQueueRunner::exitCode($first));
        $this->assertSame(
            'előjegyzett értesítés: 1 (Tavaszi kupa: 5 cím); elküldve: 3, sikertelen: 0, beragadt: 0, sorba visszatéve: 0',
            MailQueueRunner::formatSummary($first)
        );

        // A zár felszabadult: a következő futás folytatja, újra nem jegyez elő
        $second = $runner->run();

        $this->assertTrue($second['ran']);
        $this->assertSame([], $second['queued']);
        $this->assertSame(2, $second['sent']);
        $this->assertSame(5, $mailer->callCount());
        $this->assertCount(5, array_unique($mailer->recipients()));
        $this->assertSame('sent', $this->db->query('SELECT status FROM competition_notifications')->fetchColumn());

        // Üres futás: nincs tevékenység
        $third = $runner->run();
        $this->assertFalse(MailQueueRunner::hasActivity($third));
        $this->assertTrue(MailQueueRunner::hasActivity($second));
    }

    public function testFailedSendGivesExitCodeOne(): void
    {
        $emails = $this->seedMembers(2);
        $this->createDueCompetition('Őszi kupa');
        $mailer = new FakeMailer([$emails[0] => 'SMTP Error: elutasítva']);
        $runner = new MailQueueRunner(new NotificationService($this->db, $mailer), $this->lockPath);

        $summary = $runner->run();

        $this->assertSame(1, $summary['sent']);
        $this->assertSame(1, $summary['failed']);
        $this->assertSame(MailQueueRunner::EXIT_FAILED, MailQueueRunner::exitCode($summary));
    }

    public function testStaleItemCountsAsFailure(): void
    {
        $summary = ['sent' => 4, 'failed' => 0, 'stale' => 1, 'released' => 0];

        $this->assertSame(MailQueueRunner::EXIT_FAILED, MailQueueRunner::exitCode($summary));
        $this->assertSame(MailQueueRunner::EXIT_OK, MailQueueRunner::exitCode(['stale' => 0] + $summary));
    }

    public function testHeldLockSkipsRunWithoutTouchingQueue(): void
    {
        $this->seedMembers(3);
        $this->createDueCompetition('Téli kupa');
        $mailer = new FakeMailer();
        $runner = new MailQueueRunner(new NotificationService($this->db, $mailer), $this->lockPath);

        // Egy "előző futás" tartja a zárat
        mkdir(dirname($this->lockPath), 0775, true);
        $held = fopen($this->lockPath, 'c');
        $this->assertTrue(flock($held, LOCK_EX | LOCK_NB));

        try {
            $summary = $runner->run();
        } finally {
            flock($held, LOCK_UN);
            fclose($held);
        }

        $this->assertFalse($summary['ran']);
        $this->assertSame(0, $mailer->callCount());
        $this->assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM competition_notifications')->fetchColumn());
        $this->assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM mail_queue')->fetchColumn());
        $this->assertSame(MailQueueRunner::EXIT_OK, MailQueueRunner::exitCode($summary));
        $this->assertSame('Egy korábbi feldolgozás még fut, ez a futás kimaradt.', MailQueueRunner::formatSummary($summary));

        // A zár elengedése után lefut
        $this->assertTrue($runner->run()['ran']);
        $this->assertSame(3, $mailer->callCount());
    }

    public function testLimitsFromConfigUseDefaultsForMissingOrInvalidValues(): void
    {
        $this->assertSame(['batch' => 30, 'time_budget' => 45], MailQueueRunner::limitsFromConfig([]));
        $this->assertSame(
            ['batch' => 10, 'time_budget' => 20],
            MailQueueRunner::limitsFromConfig(['queue_batch' => 10, 'queue_time_budget' => ' 20 '])
        );
        $this->assertSame(
            ['batch' => 30, 'time_budget' => 45],
            MailQueueRunner::limitsFromConfig(['queue_batch' => 0, 'queue_time_budget' => 'abc'])
        );
        $this->assertSame(
            ['batch' => 30, 'time_budget' => 45],
            MailQueueRunner::limitsFromConfig(['queue_batch' => -5, 'queue_time_budget' => 4.5])
        );
    }

    public function testConstructorRejectsNonPositiveLimits(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new MailQueueRunner(new NotificationService($this->db, new FakeMailer()), $this->lockPath, 0, 45);
    }

    /**
     * @return list<string>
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
     * Verseny, amelynek nevezése már nyitva van (nincs nyitódátum), a
     * határidő a jövőben: a nevezésindítási értesítés esedékes.
     */
    private function createDueCompetition(string $name): void
    {
        $this->db->prepare(
            'INSERT INTO competitions (id, name, date, venue, registration_opens_at, registration_deadline)
             VALUES (?, ?, ?, ?, NULL, ?)'
        )->execute([
            'comp-' . bin2hex(random_bytes(4)),
            $name,
            date('Y-m-d H:i:s', strtotime('+14 days')),
            'Klubhelyiség',
            date('Y-m-d H:i:s', strtotime('+7 days')),
        ]);
    }
}
