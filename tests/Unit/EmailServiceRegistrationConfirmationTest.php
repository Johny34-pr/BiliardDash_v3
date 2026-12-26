<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tests\Support\FakeMailer;

/**
 * A nevezési visszaigazolás összeállításának tesztjei.
 *
 * A buildRegistrationConfirmation() adja az előjegyzett levél tartalmát, ezért
 * pontosan ugyanazt kell visszaadnia, amit a sendRegistrationConfirmation()
 * a send()-nek átad.
 *
 * **Validates: Requirements 2.9, 3.5**
 */
class EmailServiceRegistrationConfirmationTest extends TestCase
{
    private const DATA = [
        'competitionName' => 'Tavaszi <Kupa> & "Döntő"',
        'competitionDate' => '2026. 04. 12.',
        'competitionVenue' => 'Okány, Klubház',
        'fullName' => 'Kovács Árpád',
        'email' => 'arpad@example.com',
        'phone' => '+36 30 123 4567',
    ];

    public function testBuildMatchesWhatSendPassesToSend(): void
    {
        $mailer = new FakeMailer();

        $built = $mailer->buildRegistrationConfirmation(self::DATA);
        $result = $mailer->sendRegistrationConfirmation('arpad@example.com', self::DATA);

        $this->assertTrue($result);
        $this->assertSame([
            ['to' => 'arpad@example.com', 'subject' => $built['subject'], 'html' => $built['html']],
        ], $mailer->getCalls());
    }

    public function testBuildKeepsExistingSubjectAndEscapedBody(): void
    {
        $built = (new FakeMailer())->buildRegistrationConfirmation(self::DATA);

        $this->assertSame(['subject', 'html'], array_keys($built));
        $this->assertSame('Nevezés visszaigazolás - Tavaszi <Kupa> & "Döntő"', $built['subject']);
        $this->assertStringStartsWith('<!DOCTYPE html>', $built['html']);
        $this->assertStringContainsString('Tavaszi &lt;Kupa&gt; &amp; &quot;Döntő&quot;', $built['html']);
        $this->assertStringContainsString('Kovács Árpád', $built['html']);
        $this->assertStringNotContainsString('<Kupa>', $built['html']);
    }

    public function testSendReturnsFalseWhenDeliveryFails(): void
    {
        $mailer = new FakeMailer(['arpad@example.com' => null]);

        $this->assertFalse($mailer->sendRegistrationConfirmation('arpad@example.com', self::DATA));
        $this->assertSame(1, $mailer->callCount());
    }
}
