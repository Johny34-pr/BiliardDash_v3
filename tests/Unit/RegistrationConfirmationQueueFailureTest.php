<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\CompetitionService;
use App\Services\EmailService;
use App\Services\MailQueueService;
use PDO;
use RuntimeException;
use Tests\Support\FakeMailer;
use Tests\TestCase;

/**
 * Példateszt: a visszaigazolás előjegyzésének hibája nem vonja vissza a
 * nevezést.
 *
 * A levélsor (enqueueOne) vagy a levél összeállítása (buildRegistrationConfirmation)
 * kivételt dob; a nevezés ettől még rögzítve marad, a nevezőszám nő, a
 * hívó nem kap kivételt, levél nem megy ki és nem kerül a sorba. A hiba a
 * nevezés azonosítójával naplózódik, a nevező címe nélkül.
 *
 * **Validates: Requirements 3.10**
 */
class RegistrationConfirmationQueueFailureTest extends TestCase
{
    private const QUEUE_ERROR = 'Levélsor nem elérhető';
    private const BUILD_ERROR = 'Sablon nem állítható össze';

    private string $errorLogFile;
    private string|false $previousErrorLog;

    protected function setUp(): void
    {
        parent::setUp();

        // Az előjegyzés hibáját a szolgáltatás error_log()-gal naplózza:
        // ideiglenes fájlba irányítjuk, hogy a tartalma ellenőrizhető legyen.
        $this->errorLogFile = tempnam(sys_get_temp_dir(), 'reg-confirm-log-');
        $this->previousErrorLog = ini_set('error_log', $this->errorLogFile);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->previousErrorLog === false ? '' : $this->previousErrorLog);
        if (is_file($this->errorLogFile)) {
            unlink($this->errorLogFile);
        }

        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // Hibát dobó levélsor (enqueueOne)
    // ------------------------------------------------------------------

    public function testRegisterForCompetitionSurvivesQueueFailure(): void
    {
        $mailer = new FakeMailer();
        $service = new CompetitionService($this->db, $mailer, $this->throwingQueue($mailer));
        $competitionId = $this->createOpenCompetition();
        $email = 'vendeg.nevezo@example.com';

        $registration = $service->registerForCompetition($competitionId, [
            'fullName' => 'Vendég Nevező',
            'email' => $email,
            'phone' => '+36301234567',
        ]);

        $this->assertRegistrationKept($competitionId, $registration, $email, 1);
        $this->assertNothingQueuedOrSent($mailer);
        $this->assertFailureLogged([$registration['id']], [$email], self::QUEUE_ERROR);
    }

    public function testRegisterSelfAndRegisterAsAdminSurviveQueueFailure(): void
    {
        $mailer = new FakeMailer();
        $service = new CompetitionService($this->db, $mailer, $this->throwingQueue($mailer));
        $competitionId = $this->createOpenCompetition();

        $memberEmail = 'tag.nevezo@example.com';
        $this->db->prepare(
            'INSERT INTO users (id, name, email, phone, password_hash) VALUES (?, ?, ?, ?, ?)'
        )->execute(['user-001', 'Tag Nevező', $memberEmail, '+36301111111', 'hash']);

        $self = $service->registerSelf(
            $competitionId,
            ['id' => 'user-001', 'name' => 'Tag Nevező', 'email' => $memberEmail],
            '+36302222222'
        );
        $this->assertRegistrationKept($competitionId, $self, $memberEmail, 1);

        $adminEmail = 'admin.altal@example.com';
        $byAdmin = $service->registerAsAdmin($competitionId, [
            'fullName' => 'Szervező Által Felvitt',
            'email' => $adminEmail,
            'phone' => '+36303333333',
        ]);
        $this->assertRegistrationKept($competitionId, $byAdmin, $adminEmail, 2);

        $this->assertNothingQueuedOrSent($mailer);
        $this->assertFailureLogged(
            [$self['id'], $byAdmin['id']],
            [$memberEmail, $adminEmail],
            self::QUEUE_ERROR
        );
    }

    // ------------------------------------------------------------------
    // Hibát dobó levél-összeállítás (buildRegistrationConfirmation)
    // ------------------------------------------------------------------

    public function testRegistrationSurvivesConfirmationBuildFailure(): void
    {
        $mailer = new class () extends FakeMailer {
            public function buildRegistrationConfirmation(array $data): array
            {
                throw new RuntimeException('Sablon nem állítható össze');
            }
        };
        // Valódi levélsor: a hiba az összeállításnál keletkezik
        $service = new CompetitionService($this->db, $mailer, new MailQueueService($this->db, $mailer));
        $competitionId = $this->createOpenCompetition();
        $email = 'sablon.hiba@example.com';

        $registration = $service->registerForCompetition($competitionId, [
            'fullName' => 'Sablon Hiba',
            'email' => $email,
            'phone' => '+36304444444',
        ]);

        $this->assertRegistrationKept($competitionId, $registration, $email, 1);
        $this->assertNothingQueuedOrSent($mailer);
        $this->assertFailureLogged([$registration['id']], [$email], self::BUILD_ERROR);
    }

    // ------------------------------------------------------------------
    // Segédmetódusok
    // ------------------------------------------------------------------

    /**
     * Levélsor, amelynek enqueueOne() hívása mindig kivételt dob.
     */
    private function throwingQueue(EmailService $mailer): MailQueueService
    {
        return new class ($this->db, $mailer) extends MailQueueService {
            public function enqueueOne(
                string $dedupeKey,
                string $to,
                string $subject,
                string $html,
                ?string $notificationId = null
            ): bool {
                throw new RuntimeException('Levélsor nem elérhető');
            }
        };
    }

    /**
     * A visszaadott nevezés az adatbázisban is megvan, és a verseny
     * nevezőszáma a várt értéken áll.
     *
     * @param array<string, mixed> $registration
     */
    private function assertRegistrationKept(
        string $competitionId,
        array $registration,
        string $email,
        int $expectedCount
    ): void {
        $this->assertSame($email, $registration['email']);

        $stmt = $this->db->prepare('SELECT email FROM registrations WHERE id = ? AND competition_id = ?');
        $stmt->execute([$registration['id'], $competitionId]);
        $this->assertSame($email, $stmt->fetchColumn(), 'A nevezés nem maradt rögzítve');

        $stmt = $this->db->prepare('SELECT registrant_count FROM competitions WHERE id = ?');
        $stmt->execute([$competitionId]);
        $this->assertSame($expectedCount, (int) $stmt->fetchColumn(), 'A nevezőszám nem nőtt');
    }

    private function assertNothingQueuedOrSent(FakeMailer $mailer): void
    {
        $this->assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM mail_queue')->fetchColumn());
        $this->assertSame(0, $mailer->callCount(), 'A kérés útján levél ment ki');
    }

    /**
     * Minden nevezés azonosítója naplózódott a hibaokkal együtt, a nevezők
     * címe viszont nem került a naplóba.
     *
     * @param list<string> $registrationIds
     * @param list<string> $emails
     */
    private function assertFailureLogged(array $registrationIds, array $emails, string $reason): void
    {
        $log = (string) file_get_contents($this->errorLogFile);

        foreach ($registrationIds as $id) {
            $this->assertStringContainsString($id, $log, "A {$id} nevezés hibája nem naplózódott");
        }
        $this->assertStringContainsString($reason, $log);

        foreach ($emails as $email) {
            $this->assertStringNotContainsString($email, $log, 'A napló a nevező címét tartalmazza');
        }
    }

    /**
     * Nyitott nevezésű verseny: a nyitódátum a múltban, a határidő a jövőben.
     */
    private function createOpenCompetition(): string
    {
        $id = 'comp-' . bin2hex(random_bytes(4));

        $this->db->prepare(
            'INSERT INTO competitions (id, name, date, venue, registration_opens_at, registration_deadline)
             VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([
            $id,
            'Őszi kupa',
            date('Y-m-d H:i:s', strtotime('+14 days')),
            'Klubhelyiség',
            date('Y-m-d H:i:s', strtotime('-1 day')),
            date('Y-m-d H:i:s', strtotime('+7 days')),
        ]);

        return $id;
    }
}
