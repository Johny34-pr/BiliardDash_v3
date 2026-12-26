<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controllers\AdminController;
use App\Services\NotificationService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * A szervezőnek adott visszajelzés szövegei egy értesítés előjegyzése után.
 *
 * Az AdminController::describeNotification() privát, és csak a kapott
 * eredménytömbből dolgozik, ezért a vezérlőt konstruktor (adatbázis,
 * levélbeállítás) nélkül példányosítjuk, és reflexióval hívjuk.
 *
 * **Validates: Requirements 2.5, 2.7**
 */
class AdminNotificationFeedbackTest extends TestCase
{
    private AdminController $controller;
    private ReflectionMethod $describeMethod;

    protected function setUp(): void
    {
        parent::setUp();

        $reflection = new ReflectionClass(AdminController::class);
        $this->controller = $reflection->newInstanceWithoutConstructor();
        $this->describeMethod = $reflection->getMethod('describeNotification');
    }

    public function testQueuedResultReportsCountAndBackgroundSending(): void
    {
        $message = $this->describe(['queued' => 12, 'skipped' => false, 'reason' => null]);

        $this->assertSame(
            'Értesítés előjegyezve 12 tagnak. A levelek a háttérben, néhány percen belül mennek ki.',
            $message
        );
    }

    public function testSkippedResultReturnsReasonAsIs(): void
    {
        $this->assertSame(
            NotificationService::REASON_NO_RECIPIENTS,
            $this->describe(['queued' => 0, 'skipped' => true, 'reason' => NotificationService::REASON_NO_RECIPIENTS])
        );
        $this->assertSame(
            NotificationService::REASON_ALREADY_QUEUED,
            $this->describe(['queued' => 0, 'skipped' => true, 'reason' => NotificationService::REASON_ALREADY_QUEUED])
        );
    }

    public function testFailedResultSaysNotQueuedWithReason(): void
    {
        $message = $this->describe([
            'queued' => 0,
            'skipped' => false,
            'reason' => NotificationService::REASON_ENQUEUE_FAILED,
        ]);

        $this->assertSame(
            'Az értesítés NEM lett előjegyezve. ' . NotificationService::REASON_ENQUEUE_FAILED,
            $message
        );
    }

    public function testFailedResultWithoutReasonFallsBackToUnknownError(): void
    {
        $this->assertSame(
            'Az értesítés NEM lett előjegyezve. Ismeretlen hiba.',
            $this->describe(['queued' => 0, 'skipped' => false, 'reason' => null])
        );
    }

    /**
     * @param array{queued:int, skipped:bool, reason:?string} $result
     */
    private function describe(array $result): string
    {
        return $this->describeMethod->invoke($this->controller, $result);
    }
}
