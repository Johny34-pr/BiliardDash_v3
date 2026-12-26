<?php
declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * A szervezői versenylista értesítési oszlopa: állapotjelvények,
 * újraküldés gomb és a beragadt levélsor figyelmeztetése (2.7, 2.8).
 *
 * A nézetet közvetlenül, a vezérlő által átadott változókkal rendereljük.
 */
class CompetitionListViewTest extends TestCase
{
    private const VIEW = __DIR__ . '/../../src/Views/admin/competitions/index.php';

    /**
     * Nyitott nevezésű verseny (a nyitódátum múltbeli, a határidő jövőbeli)
     */
    private function competition(string $id = 'c1'): array
    {
        return [
            'id' => $id,
            'name' => 'Tavaszi kupa',
            'season_name' => '2026',
            'date' => date('Y-m-d', strtotime('+20 days')),
            'venue' => 'Klubház',
            'registration_opens_at' => date('Y-m-d H:i:s', strtotime('-1 day')),
            'registration_deadline' => date('Y-m-d H:i:s', strtotime('+10 days')),
            'registrant_count' => 3,
        ];
    }

    private function render(array $vars): string
    {
        extract($vars);
        ob_start();
        require self::VIEW;

        return (string) ob_get_clean();
    }

    public function testWithoutStatusBothSendButtonsAreShown(): void
    {
        $html = $this->render([
            'competitions' => [$this->competition()],
            'notificationStatuses' => [],
            'oldestPendingAt' => null,
            'recipientCount' => 12,
        ]);

        $this->assertStringContainsString('Kiírás küldése', $html);
        $this->assertStringContainsString('Nevezés küldése', $html);
        $this->assertStringContainsString('value="announced"', $html);
        $this->assertStringContainsString('value="registration_open"', $html);
        $this->assertStringContainsString('12 tagnak', $html);
        $this->assertStringNotContainsString('alert-warning', $html);
    }

    public function testQueuedAndSentStatusesReplaceTheButtons(): void
    {
        $html = $this->render([
            'competitions' => [$this->competition()],
            'notificationStatuses' => [
                'c1' => [
                    'announced' => ['status' => 'sent', 'queued' => 10, 'sent' => 9, 'failed' => 1, 'last_error' => null],
                    'registration_open' => ['status' => 'queued', 'queued' => 10, 'sent' => 3, 'failed' => 1, 'last_error' => null],
                ],
            ],
            'oldestPendingAt' => date('Y-m-d H:i:s', strtotime('-2 minutes')),
            'recipientCount' => 10,
        ]);

        $this->assertMatchesRegularExpression('/Kiírás kiküldve \(9, 1 sikertelen\)/', $html);
        $this->assertMatchesRegularExpression('/Nevezés: előjegyezve \(4\/10\)/', $html);
        $this->assertStringNotContainsString('<form method="POST" action="/admin/versenyek/c1/ertesites"', $html);
        // 2 perce váró levél még nem ok a figyelmeztetésre
        $this->assertStringNotContainsString('alert-warning', $html);
    }

    public function testSentWithoutFailuresOmitsTheFailedCount(): void
    {
        $html = $this->render([
            'competitions' => [$this->competition()],
            'notificationStatuses' => [
                'c1' => ['announced' => ['status' => 'sent', 'queued' => 5, 'sent' => 5, 'failed' => 0, 'last_error' => null]],
            ],
            'oldestPendingAt' => null,
            'recipientCount' => 5,
        ]);

        $this->assertStringContainsString('Kiírás kiküldve (5)', $html);
        $this->assertStringNotContainsString('0 sikertelen', $html);
    }

    public function testFailedShowsEscapedReasonAndResendButton(): void
    {
        $html = $this->render([
            'competitions' => [$this->competition()],
            'notificationStatuses' => [
                'c1' => ['announced' => ['status' => 'failed', 'queued' => 2, 'sent' => 0, 'failed' => 2, 'last_error' => 'SMTP <hiba> & elutasítva']],
            ],
            'oldestPendingAt' => null,
            'recipientCount' => 2,
        ]);

        $this->assertStringContainsString('Kiírás: sikertelen', $html);
        $this->assertStringContainsString('SMTP &lt;hiba&gt; &amp; elutasítva', $html);
        $this->assertStringNotContainsString('<hiba>', $html);
        $this->assertStringContainsString('Kiírás újraküldése', $html);
        $this->assertStringContainsString('value="announced"', $html);
    }

    public function testStalledQueueShowsWarning(): void
    {
        $html = $this->render([
            'competitions' => [],
            'notificationStatuses' => [],
            'oldestPendingAt' => date('Y-m-d H:i:s', strtotime('-11 minutes')),
            'recipientCount' => 0,
        ]);

        $this->assertStringContainsString('alert-warning', $html);
        $this->assertStringContainsString('tools/process-mail-queue.php', $html);
    }

    public function testMissingVariablesAreTolerated(): void
    {
        $html = $this->render(['competitions' => [$this->competition()]]);

        $this->assertStringContainsString('Kiírás küldése', $html);
    }
}
