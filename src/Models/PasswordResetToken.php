<?php

declare(strict_types=1);

namespace App\Models;

use PDO;

/**
 * Az "elfelejtett jelszó" levelekben kiküldött tokenek.
 *
 * Csak a token SHA-256 lenyomata kerül az adatbázisba, maga a token kizárólag
 * a levélben szerepel. Az időpontokat a hívó adja meg 'Y-m-d H:i:s'
 * formában, hogy az összehasonlítás ne függjön az adatbázis időzónájától.
 */
class PasswordResetToken
{
    public function __construct(private PDO $db)
    {
    }

    /**
     * Új token mentése.
     *
     * @param string $tokenHash A token SHA-256 lenyomata
     */
    public function create(
        string $id,
        string $userId,
        string $tokenHash,
        string $expiresAt,
        string $createdAt
    ): bool {
        $stmt = $this->db->prepare(
            'INSERT INTO password_reset_tokens (id, user_id, token_hash, expires_at, created_at)
             VALUES (:id, :user_id, :token_hash, :expires_at, :created_at)'
        );

        return $stmt->execute([
            ':id' => $id,
            ':user_id' => $userId,
            ':token_hash' => $tokenHash,
            ':expires_at' => $expiresAt,
            ':created_at' => $createdAt,
        ]);
    }

    /**
     * Még érvényes token keresése a lenyomata alapján.
     *
     * @param string $now 'Y-m-d H:i:s' formátumú jelenlegi időpont
     * @return array{id:string, user_id:string, expires_at:string}|null
     */
    public function findValidByHash(string $tokenHash, string $now): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT id, user_id, expires_at
             FROM password_reset_tokens
             WHERE token_hash = :token_hash AND expires_at > :now'
        );
        $stmt->execute([':token_hash' => $tokenHash, ':now' => $now]);

        $result = $stmt->fetch();

        return $result !== false ? $result : null;
    }

    /**
     * Kért-e a fiókhoz levelet a megadott időpont óta.
     *
     * Az ismételt kérések fékezéséhez: egy fiókra rövid időn belül ne
     * lehessen sok levelet küldetni.
     */
    public function existsForUserSince(string $userId, string $since): bool
    {
        $stmt = $this->db->prepare(
            'SELECT 1 FROM password_reset_tokens
             WHERE user_id = :user_id AND created_at > :since
             LIMIT 1'
        );
        $stmt->execute([':user_id' => $userId, ':since' => $since]);

        return $stmt->fetch() !== false;
    }

    /**
     * Egy token törlése.
     *
     * @return bool true, ha a token létezett és most törlődött. A jelszócsere
     *              ezzel "foglalja le" a tokent: két párhuzamos beküldésből
     *              csak az egyiknél ad true-t.
     */
    public function delete(string $id): bool
    {
        $stmt = $this->db->prepare('DELETE FROM password_reset_tokens WHERE id = :id');
        $stmt->execute([':id' => $id]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Egy fiók összes tokenjének törlése.
     *
     * Minden jelszócserénél kell: a már kiküldött hivatkozásokkal ne
     * lehessen utólag felülírni az új jelszót.
     */
    public function deleteAllForUser(string $userId): bool
    {
        $stmt = $this->db->prepare('DELETE FROM password_reset_tokens WHERE user_id = :user_id');

        return $stmt->execute([':user_id' => $userId]);
    }

    /**
     * A lejárt tokenek eltakarítása.
     *
     * @return int A törölt sorok száma
     */
    public function deleteExpired(string $now): int
    {
        $stmt = $this->db->prepare('DELETE FROM password_reset_tokens WHERE expires_at <= :now');
        $stmt->execute([':now' => $now]);

        return $stmt->rowCount();
    }
}
