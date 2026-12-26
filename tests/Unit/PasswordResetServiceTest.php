<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\AppException;
use App\Services\PasswordResetService;
use Tests\Support\FakeMailer;
use Tests\TestCase;

/**
 * Önkiszolgáló jelszó-visszaállítás: kérés, fékezés, lejárat, egyszeri
 * felhasználás és a többi jelszócserével való együttműködés.
 */
class PasswordResetServiceTest extends TestCase
{
    private const EMAIL = 'kovacs.janos@example.com';
    private const OLD_PASSWORD = 'regi-jelszo-123';

    private FakeMailer $mailer;
    private PasswordResetService $service;

    /** A szolgáltatás órája; a tesztek léptetik */
    private int $now;

    /** @var array{id:string, name:string, email:string} */
    private array $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->now = strtotime('2026-03-01 10:00:00');
        $this->mailer = new FakeMailer();
        $this->service = new PasswordResetService($this->db, $this->mailer, fn (): int => $this->now);

        $this->user = $this->createAuthService()->register(
            'Kovács János',
            self::EMAIL,
            '+36301234567',
            'Okány',
            self::OLD_PASSWORD
        );
    }

    public function testExistingAccountReceivesLinkAndOnlyHashIsStored(): void
    {
        $this->assertTrue($this->service->requestReset(self::EMAIL));

        $this->assertSame([self::EMAIL], $this->mailer->recipients());

        $token = $this->tokenFromLastMail();
        $stored = $this->db->query('SELECT user_id, token_hash, expires_at FROM password_reset_tokens')->fetchAll();

        $this->assertCount(1, $stored);
        $this->assertSame($this->user['id'], $stored[0]['user_id']);
        $this->assertSame(hash('sha256', $token), $stored[0]['token_hash']);
        $this->assertSame('2026-03-01 11:00:00', $stored[0]['expires_at']);
        $this->assertStringNotContainsString($token, $stored[0]['token_hash']);
    }

    public function testEmailLookupIgnoresCaseAndWhitespace(): void
    {
        $this->assertTrue($this->service->requestReset('  KOVACS.Janos@Example.com '));

        $this->assertSame([self::EMAIL], $this->mailer->recipients());
    }

    public function testUnknownEmailLooksSuccessfulButSendsNothing(): void
    {
        $this->assertTrue($this->service->requestReset('nincs.ilyen@example.com'));

        $this->assertSame(0, $this->mailer->callCount());
        $this->assertSame(0, $this->tokenCount());
    }

    public function testRepeatedRequestIsThrottledThenAllowed(): void
    {
        $this->service->requestReset(self::EMAIL);

        $this->now += PasswordResetService::RESEND_THROTTLE_SECONDS - 1;
        $this->assertTrue($this->service->requestReset(self::EMAIL), 'A fékezett kérés kívülről sikeresnek látszik');
        $this->assertSame(1, $this->mailer->callCount());

        $this->now += 2;
        $this->service->requestReset(self::EMAIL);
        $this->assertSame(2, $this->mailer->callCount());
    }

    public function testFailedSendReportsErrorAndDropsToken(): void
    {
        $this->mailer->failAddress(self::EMAIL, 'SMTP nem elérhető');

        $this->assertFalse($this->service->requestReset(self::EMAIL));
        $this->assertSame(0, $this->tokenCount());

        // A ki nem ment levél nem fékezi az azonnali újrapróbálkozást
        $this->mailer = new FakeMailer();
        $service = new PasswordResetService($this->db, $this->mailer, fn (): int => $this->now);

        $this->assertTrue($service->requestReset(self::EMAIL));
        $this->assertSame(1, $this->mailer->callCount());
    }

    public function testTokenResolvesToUserUntilItExpires(): void
    {
        $this->service->requestReset(self::EMAIL);
        $token = $this->tokenFromLastMail();

        $this->assertSame($this->user['id'], $this->service->findUserByToken($token)['id'] ?? null);

        $this->now += PasswordResetService::TOKEN_LIFETIME_MINUTES * 60;
        $this->assertNull($this->service->findUserByToken($token));
    }

    public function testMalformedTokenIsRejected(): void
    {
        $this->service->requestReset(self::EMAIL);
        $token = $this->tokenFromLastMail();

        $this->assertNull($this->service->findUserByToken(''));
        $this->assertNull($this->service->findUserByToken(strtoupper($token)));
        $this->assertNull($this->service->findUserByToken($token . 'a'));
        $this->assertNull($this->service->findUserByToken("' OR 1=1 --"));
    }

    public function testResetChangesPasswordAndTokenWorksOnlyOnce(): void
    {
        $this->service->requestReset(self::EMAIL);
        $token = $this->tokenFromLastMail();

        $user = $this->service->resetPassword($token, 'uj-jelszo-456');

        $this->assertSame($this->user['id'], $user['id']);

        $auth = $this->createAuthService();
        $this->assertNotNull($auth->attemptLogin(self::EMAIL, 'uj-jelszo-456'));
        $this->assertNull($auth->attemptLogin(self::EMAIL, self::OLD_PASSWORD));

        try {
            $this->service->resetPassword($token, 'harmadik-jelszo');
            $this->fail('A felhasznált token másodszor is működött');
        } catch (AppException $e) {
            $this->assertSame(AppException::DEADLINE_PASSED, $e->getCode());
        }

        $this->assertNotNull($auth->attemptLogin(self::EMAIL, 'uj-jelszo-456'));
    }

    public function testResetInvalidatesEveryOtherLinkOfTheAccount(): void
    {
        $this->service->requestReset(self::EMAIL);
        $first = $this->tokenFromLastMail();

        $this->now += PasswordResetService::RESEND_THROTTLE_SECONDS + 1;
        $this->service->requestReset(self::EMAIL);
        $second = $this->tokenFromLastMail();

        $this->assertNotSame($first, $second);
        $this->assertNotNull($this->service->findUserByToken($first), 'A korábbi levél is működik, amíg él');

        $this->service->resetPassword($second, 'uj-jelszo-456');

        $this->assertNull($this->service->findUserByToken($first));
        $this->assertSame(0, $this->tokenCount());
    }

    public function testExpiredTokenCannotResetPassword(): void
    {
        $this->service->requestReset(self::EMAIL);
        $token = $this->tokenFromLastMail();

        $this->now += PasswordResetService::TOKEN_LIFETIME_MINUTES * 60 + 1;

        $this->expectException(AppException::class);
        $this->expectExceptionCode(AppException::DEADLINE_PASSED);

        $this->service->resetPassword($token, 'uj-jelszo-456');
    }

    public function testShortPasswordIsRejectedAndTokenStaysUsable(): void
    {
        $this->service->requestReset(self::EMAIL);
        $token = $this->tokenFromLastMail();

        try {
            $this->service->resetPassword($token, 'rovid');
            $this->fail('A rövid jelszót elfogadta');
        } catch (AppException $e) {
            $this->assertSame(AppException::VALIDATION_ERROR, $e->getCode());
        }

        $this->assertNotNull($this->service->findUserByToken($token));
        $this->assertNotNull($this->createAuthService()->attemptLogin(self::EMAIL, self::OLD_PASSWORD));
    }

    public function testOwnPasswordChangeInvalidatesPendingLinks(): void
    {
        $this->service->requestReset(self::EMAIL);
        $token = $this->tokenFromLastMail();

        $this->createAuthService()->changeOwnPassword($this->user['id'], self::OLD_PASSWORD, 'sajat-uj-jelszo');

        $this->assertNull($this->service->findUserByToken($token));
    }

    public function testOrganizerResetInvalidatesPendingLinks(): void
    {
        $this->service->requestReset(self::EMAIL);
        $token = $this->tokenFromLastMail();

        $this->createAuthService()->resetPassword($this->user['id']);

        $this->assertNull($this->service->findUserByToken($token));
    }

    public function testDeletingAccountRemovesItsTokens(): void
    {
        $this->service->requestReset(self::EMAIL);

        $this->createAuthService()->deleteUser($this->user['id']);

        $this->assertSame(0, $this->tokenCount());
    }

    public function testMailContainsNameLinkAndLifetimeButNoPassword(): void
    {
        $this->service->requestReset(self::EMAIL);

        $mail = $this->mailer->getCalls()[0];

        $this->assertStringContainsString('Kovács János', $mail['html']);
        $this->assertStringContainsString(PasswordResetService::TOKEN_LIFETIME_MINUTES . ' percig', $mail['html']);
        $this->assertMatchesRegularExpression('#https?://[^"<\s]+/jelszo-visszaallitas/[a-f0-9]{64}#', $mail['html']);
        $this->assertStringNotContainsString(self::OLD_PASSWORD, $mail['html']);
    }

    public function testResetValidationRules(): void
    {
        $validation = $this->createValidationService();

        $empty = $validation->validatePasswordReset(['password' => '', 'passwordConfirm' => '']);
        $this->assertSame('Add meg az új jelszót', $empty->getError('password'));

        $short = $validation->validatePasswordReset(['password' => 'rovid', 'passwordConfirm' => 'rovid']);
        $this->assertNotNull($short->getError('password'));

        $mismatch = $validation->validatePasswordReset(['password' => 'jo-jelszo-1', 'passwordConfirm' => 'jo-jelszo-2']);
        $this->assertSame('A két jelszó nem egyezik', $mismatch->getError('passwordConfirm'));

        $this->assertTrue(
            $validation->validatePasswordReset(['password' => 'jo-jelszo-1', 'passwordConfirm' => 'jo-jelszo-1'])->isValid()
        );

        $this->assertFalse($validation->validatePasswordResetRequest(['email' => 'nem-email'])->isValid());
        $this->assertTrue($validation->validatePasswordResetRequest(['email' => self::EMAIL])->isValid());
    }

    private function tokenFromLastMail(): string
    {
        $calls = $this->mailer->getCalls();
        $this->assertNotEmpty($calls, 'Nem ment ki levél');

        preg_match('#/jelszo-visszaallitas/([a-f0-9]{64})#', end($calls)['html'], $matches);
        $this->assertArrayHasKey(1, $matches, 'A levélben nincs visszaállító hivatkozás');

        return $matches[1];
    }

    private function tokenCount(): int
    {
        return (int) $this->db->query('SELECT COUNT(*) FROM password_reset_tokens')->fetchColumn();
    }
}
