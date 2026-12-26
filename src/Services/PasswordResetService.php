<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\AppException;
use App\Models\PasswordResetToken;
use App\Models\User;
use PDO;
use Ramsey\Uuid\Uuid;
use Throwable;

/**
 * Önkiszolgáló jelszó-visszaállítás e-mailben ("elfelejtett jelszó").
 *
 * A folyamat
 * ----------
 *   1. A tag megadja az e-mail címét. Ha van ilyen fiók, a rendszer egy
 *      véletlen tokent állít elő, és a hivatkozást elküldi a fiók címére.
 *   2. A hivatkozás megnyitásakor a token érvényességét ellenőrizzük.
 *   3. Az új jelszó mentésekor a tokent felhasználjuk (töröljük), és a fiók
 *      összes többi tokenje is érvényét veszti.
 *
 * Biztonsági döntések
 * -------------------
 *   - A token 256 bites véletlen érték; az adatbázisba csak a SHA-256
 *     lenyomata kerül. Egy kiszivárgott adatbázisból így nem lehet jelszót
 *     visszaállítani.
 *   - A hivatkozás TOKEN_LIFETIME_MINUTES percig él, és egyszer
 *     használható.
 *   - Ugyanarra a fiókra RESEND_THROTTLE_SECONDS másodpercen belül nem megy
 *     ki újabb levél, hogy az űrlappal ne lehessen elárasztani valakinek a
 *     postafiókját. A fékezett kérés kívülről ugyanúgy néz ki, mint a
 *     sikeres.
 *   - A válasz nem árulja el, létezik-e fiók a címmel. (A regisztráció a
 *     foglalt címet egyébként jelzi, ezért ez nem teljes védelem a fiókok
 *     felderítése ellen, de ez az űrlap legalább nem ad hozzá újabb utat.)
 *
 * A levél a kérésben, azonnal megy ki, nem a levélsoron át: a tag a levelet
 * várja, és a sorba írt HTML a hivatkozást nyílt szövegként tárolná.
 */
class PasswordResetService
{
    /** Ennyi percig érvényes a kiküldött hivatkozás */
    public const TOKEN_LIFETIME_MINUTES = 60;

    /** Ennyi másodpercen belül nem megy ki újabb levél ugyanarra a fiókra */
    public const RESEND_THROTTLE_SECONDS = 120;

    /** A token hossza bájtban (hexben ennek a kétszerese) */
    private const TOKEN_BYTES = 32;

    /** A visszaállító oldal útvonala; a token ehhez fűződik */
    public const RESET_PATH = '/jelszo-visszaallitas';

    private User $userModel;
    private PasswordResetToken $tokenModel;

    /** @var callable():int Unix időbélyeg */
    private $clock;

    /**
     * @param (callable():int)|null $clock Óra a tesztekhez; alapértelmezés: time()
     */
    public function __construct(
        private PDO $db,
        private EmailService $emailService,
        ?callable $clock = null
    ) {
        $this->userModel = new User($db);
        $this->tokenModel = new PasswordResetToken($db);
        $this->clock = $clock ?? static fn (): int => time();
    }

    /**
     * Visszaállító hivatkozás kérése e-mail cím alapján.
     *
     * Nem létező fióknál és fékezett kérésnél nem küld levelet, de true-val
     * tér vissza, hogy a hívó mindhárom esetben ugyanazt a választ adja.
     *
     * @return bool false, ha a levelet a levelező nem tudta elküldeni
     */
    public function requestReset(string $email): bool
    {
        $now = ($this->clock)();

        // Alkalmankénti takarítás: a lejárt tokeneknek nincs funkciója
        $this->tokenModel->deleteExpired($this->format($now));

        $user = $this->userModel->findByEmail(mb_strtolower(trim($email)));

        if ($user === null) {
            return true;
        }

        if ($this->tokenModel->existsForUserSince(
            $user['id'],
            $this->format($now - self::RESEND_THROTTLE_SECONDS)
        )) {
            return true;
        }

        $token = bin2hex(random_bytes(self::TOKEN_BYTES));
        $tokenId = Uuid::uuid4()->toString();

        $this->tokenModel->create(
            $tokenId,
            $user['id'],
            hash('sha256', $token),
            $this->format($now + self::TOKEN_LIFETIME_MINUTES * 60),
            $this->format($now)
        );

        $sent = $this->emailService->sendPasswordResetLink(
            $user['email'],
            $user['name'],
            siteUrl(self::RESET_PATH . '/' . $token),
            self::TOKEN_LIFETIME_MINUTES
        );

        if (!$sent) {
            // A ki nem ment levél tokenje felesleges, és a fékezés miatt az
            // azonnali újrapróbálkozást is megakadályozná
            $this->tokenModel->delete($tokenId);
            error_log(
                '[PasswordResetService] A visszaállító levél nem ment ki: '
                . ($this->emailService->getLastError() ?? 'ismeretlen hiba')
            );

            return false;
        }

        return true;
    }

    /**
     * A tokenhez tartozó fiók, ha a token még érvényes.
     *
     * A visszaállító oldal ezzel dönti el, hogy az űrlapot vagy a "lejárt
     * hivatkozás" üzenetet mutassa.
     *
     * @return array{id:string, name:string, email:string, phone:string, city:string, created_at:string}|null
     */
    public function findUserByToken(string $token): ?array
    {
        $record = $this->findValidToken($token);

        return $record !== null ? $this->userModel->findById($record['user_id']) : null;
    }

    /**
     * Új jelszó beállítása a token alapján.
     *
     * A token felhasználása (törlése) és a jelszó mentése egy tranzakcióban
     * fut. A törlés eredménye dönti el, ki használta fel: két párhuzamos
     * beküldésből csak az egyik állítja be a jelszót.
     *
     * A hívónak a RememberMeService::forgetAllForUser() metódust is meg kell
     * hívnia, hogy a régi "emlékezz rám" sütik ne léptessenek be.
     *
     * @return array{id:string, name:string, email:string, phone:string, city:string, created_at:string}
     * @throws AppException Rövid jelszónál (422), vagy ha a hivatkozás
     *                      érvénytelen, lejárt vagy már felhasználták (410).
     */
    public function resetPassword(string $token, string $newPassword): array
    {
        if (mb_strlen($newPassword) < AuthService::MIN_PASSWORD_LENGTH) {
            throw AppException::validationError(
                'A jelszó legalább ' . AuthService::MIN_PASSWORD_LENGTH . ' karakter legyen'
            );
        }

        $record = $this->findValidToken($token);

        if ($record === null) {
            throw self::invalidLink();
        }

        $this->db->beginTransaction();

        try {
            if (!$this->tokenModel->delete($record['id'])) {
                // Egy párhuzamos kérés közben felhasználta
                throw self::invalidLink();
            }

            $this->userModel->updatePassword($record['user_id'], password_hash($newPassword, PASSWORD_DEFAULT));

            // A fiók korábban kiküldött, még élő hivatkozásai is megszűnnek
            $this->tokenModel->deleteAllForUser($record['user_id']);

            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }

            throw $e;
        }

        $user = $this->userModel->findById($record['user_id']);

        if ($user === null) {
            throw self::invalidLink();
        }

        return $user;
    }

    /**
     * A token formai ellenőrzése és az érvényes rekord kikeresése.
     *
     * @return array{id:string, user_id:string, expires_at:string}|null
     */
    private function findValidToken(string $token): ?array
    {
        if (preg_match('/^[a-f0-9]{' . (self::TOKEN_BYTES * 2) . '}$/', $token) !== 1) {
            return null;
        }

        return $this->tokenModel->findValidByHash(
            hash('sha256', $token),
            $this->format(($this->clock)())
        );
    }

    private static function invalidLink(): AppException
    {
        return new AppException(
            'A hivatkozás lejárt vagy már felhasználták. Kérj új levelet.',
            AppException::DEADLINE_PASSED
        );
    }

    private function format(int $timestamp): string
    {
        return date('Y-m-d H:i:s', $timestamp);
    }
}
