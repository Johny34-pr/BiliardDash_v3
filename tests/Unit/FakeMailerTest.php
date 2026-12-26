<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tests\Support\FakeMailer;

/**
 * A hamis küldő önellenőrzése: a többi teszt erre épül, ezért a rögzítésnek
 * és a címenkénti eredménynek megbízhatónak kell lennie.
 */
class FakeMailerTest extends TestCase
{
    public function testSendRecordsCallAndSucceedsByDefault(): void
    {
        $mailer = new FakeMailer();

        $this->assertTrue($mailer->send('a@example.com', 'Tárgy', '<p>x</p>'));
        $this->assertNull($mailer->getLastError());
        $this->assertSame(
            [['to' => 'a@example.com', 'subject' => 'Tárgy', 'html' => '<p>x</p>']],
            $mailer->getCalls()
        );
    }

    public function testConfiguredAddressFailsWithItsError(): void
    {
        $mailer = new FakeMailer(['Bad@Example.com' => 'Hibás cím']);

        $this->assertFalse($mailer->send('bad@example.com', 'T', 'h'));
        $this->assertSame('Hibás cím', $mailer->getLastError());

        // Sikeres küldés után a legutóbbi hiba törlődik, mint a valódinál
        $this->assertTrue($mailer->send('ok@example.com', 'T', 'h'));
        $this->assertNull($mailer->getLastError());
        $this->assertSame(2, $mailer->callCount());
    }

    public function testSendToManyRoutesThroughOverriddenSend(): void
    {
        $mailer = new FakeMailer();
        $mailer->failAddress('b@example.com');

        $result = $mailer->sendToMany(
            ['a@example.com', 'b@example.com', 'a@example.com', 'c@example.com'],
            'Körlevél',
            '<p>h</p>'
        );

        $this->assertSame(['a@example.com', 'b@example.com', 'c@example.com'], $mailer->recipients());
        $this->assertSame(2, $result['sent']);
        $this->assertSame(['b@example.com'], $result['failedAddresses']);
        // Az utolsó cím sikeres volt, ezért nincs legutóbbi hiba
        $this->assertNull($mailer->getLastError());
    }

    public function testResetClearsCallsButKeepsFailures(): void
    {
        $mailer = new FakeMailer(['x@example.com' => null]);
        $mailer->send('x@example.com', 'T', 'h');

        $mailer->reset();

        $this->assertSame(0, $mailer->callCount());
        $this->assertNull($mailer->getLastError());
        $this->assertFalse($mailer->send('x@example.com', 'T', 'h'));
        $this->assertSame(FakeMailer::DEFAULT_ERROR, $mailer->getLastError());
    }
}
