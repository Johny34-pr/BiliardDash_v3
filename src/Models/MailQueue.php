<?php

declare(strict_types=1);

namespace App\Models;

use PDO;
use PDOException;
use Ramsey\Uuid\Uuid;

/**
 * A levélsor (mail_queue) SQL műveletei.
 *
 * Egy sor egy címzettnek szóló egy levél, a kész tárggyal és HTML-lel. A
 * kérés csak előjegyez ide, a kiküldést a háttérfeldolgozó végzi.
 *
 * Állapotok: pending -> sending -> sent | failed. A sorelem legfeljebb
 * egyszer megy ki: a feldolgozó a küldés ELŐTT feltételes UPDATE-tel zárolja
 * (sending), és a megszakadt küldésű, beragadt sort sikertelennek jelöli,
 * nem küldi újra.
 *
 * Minden időbélyeg PHP-ból, paraméterként érkezik ('Y-m-d H:i:s'), hogy a
 * lekérdezések MySQL-en és SQLite-on is ugyanúgy fussanak.
 */
class MailQueue
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_SENDING = 'sending';
    public const STATUS_SENT = 'sent';
    public const STATUS_FAILED = 'failed';

    /** A beragadt (megszakadt küldésű) sorelem hibaüzenete */
    public const STALE_ERROR = 'A küldés kimenetele ismeretlen (a feldolgozó megszakadt)';

    /** Az összes állapot, a darabszámok kulcsaihoz */
    private const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_SENDING,
        self::STATUS_SENT,
        self::STATUS_FAILED,
    ];

    public function __construct(private PDO $db)
    {
    }

    /**
     * Egy levél előjegyzése.
     *
     * A dedupe_key egyedi kulcsa miatt ugyanaz a levél csak egyszer kerülhet
     * a sorba. Az ütközés NEM hiba, hanem a várt működés (ismételt indítás),
     * ezért false a visszatérés. Más adatbázishibát (például nem létező
     * értesítésre mutató kulcs) nem nyelünk el.
     *
     * @param array{
     *     id?:string,
     *     notification_id?:?string,
     *     dedupe_key:string,
     *     recipient:string,
     *     subject:string,
     *     html:string,
     *     created_at?:string
     * } $row
     * @return bool true, ha a sor bekerült; false, ha már előjegyezték
     */
    public function insertIgnoreDuplicate(array $row): bool
    {
        try {
            $stmt = $this->db->prepare(
                'INSERT INTO mail_queue
                    (id, notification_id, dedupe_key, recipient, subject, html, status, created_at)
                 VALUES
                    (:id, :notification_id, :dedupe_key, :recipient, :subject, :html, :status, :created_at)'
            );

            return $stmt->execute([
                ':id' => $row['id'] ?? Uuid::uuid4()->toString(),
                ':notification_id' => $row['notification_id'] ?? null,
                ':dedupe_key' => $row['dedupe_key'],
                ':recipient' => $row['recipient'],
                ':subject' => $row['subject'],
                ':html' => $row['html'],
                ':status' => self::STATUS_PENDING,
                ':created_at' => $row['created_at'] ?? date('Y-m-d H:i:s'),
            ]);
        } catch (PDOException $e) {
            // 23000 = integrity constraint violation (MySQL és SQLite is ezt
            // adja). Az idegen kulcs hibája is ide tartozik, ezért csak akkor
            // tekintjük ismétlésnek, ha a kulcs valóban foglalt.
            if ($e->getCode() === '23000' && $this->dedupeKeyExists($row['dedupe_key'])) {
                return false;
            }

            throw $e;
        }
    }

    /**
     * A következő függő sorelemek zárolása küldésre.
     *
     * A kiválasztás után soronként feltételes UPDATE zárol
     * (WHERE status = 'pending'). Csak az a feldolgozó kapja meg a sort,
     * amelyiknél az UPDATE 1 sort érintett, így két párhuzamos futás sem
     * küldheti el ugyanazt a levelet.
     *
     * @return array<array{id:string, notification_id:?string, dedupe_key:string, recipient:string, subject:string, html:string, status:string, locked_at:string, created_at:?string}>
     */
    public function claimNext(int $limit, string $now): array
    {
        if ($limit <= 0) {
            return [];
        }

        // A LIMIT egész szám; emulált előkészítésnél a kötött paraméter
        // szövegként kerülne be, ezért közvetlenül illesztjük be.
        $stmt = $this->db->prepare(
            'SELECT id, notification_id, dedupe_key, recipient, subject, html, created_at
             FROM mail_queue
             WHERE status = :status
             ORDER BY created_at ASC, id ASC
             LIMIT ' . $limit
        );
        $stmt->execute([':status' => self::STATUS_PENDING]);
        $candidates = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $lock = $this->db->prepare(
            'UPDATE mail_queue
             SET status = :sending, locked_at = :now
             WHERE id = :id AND status = :pending'
        );

        $claimed = [];

        foreach ($candidates as $row) {
            $lock->execute([
                ':sending' => self::STATUS_SENDING,
                ':now' => $now,
                ':id' => $row['id'],
                ':pending' => self::STATUS_PENDING,
            ]);

            if ($lock->rowCount() === 1) {
                $row['status'] = self::STATUS_SENDING;
                $row['locked_at'] = $now;
                $claimed[] = $row;
            }
        }

        return $claimed;
    }

    /**
     * Sikeres küldés rögzítése.
     */
    public function markSent(string $id, string $now): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE mail_queue
             SET status = :status, sent_at = :now, last_error = NULL
             WHERE id = :id'
        );

        return $stmt->execute([
            ':status' => self::STATUS_SENT,
            ':now' => $now,
            ':id' => $id,
        ]);
    }

    /**
     * Sikertelen küldés rögzítése a hiba okával.
     */
    public function markFailed(string $id, string $error): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE mail_queue
             SET status = :status, last_error = :error
             WHERE id = :id'
        );

        return $stmt->execute([
            ':status' => self::STATUS_FAILED,
            ':error' => $error,
            ':id' => $id,
        ]);
    }

    /**
     * Zárolt, de el nem küldött sorelemek visszaadása a sornak.
     *
     * Az időkeret lejártakor kell: ezek a levelek el sem indultak, ezért a
     * következő futás nyugodtan elküldheti őket. Csak 'sending' állapotú sort
     * állít vissza, a már lezártakat nem.
     *
     * @param string|array<string> $ids
     * @return int A visszaállított sorok száma
     */
    public function releaseToPending(string|array $ids): int
    {
        $ids = array_values((array) $ids);

        if ($ids === []) {
            return 0;
        }

        $placeholders = implode(', ', array_fill(0, count($ids), '?'));

        $stmt = $this->db->prepare(
            'UPDATE mail_queue
             SET status = ?, locked_at = NULL
             WHERE status = ? AND id IN (' . $placeholders . ')'
        );
        $stmt->execute([self::STATUS_PENDING, self::STATUS_SENDING, ...$ids]);

        return $stmt->rowCount();
    }

    /**
     * A beragadt sorelemek lezárása sikertelenként.
     *
     * Beragadt az a 'sending' sor, amelynek zárolása régebbi a megadott
     * időpontnál: a feldolgozó küldés közben állt le, és nem tudható, kiment-e
     * a levél. Kétszeres levél helyett inkább kimarad, ezért nem kerül vissza
     * a sorba.
     *
     * @param string $olderThan 'Y-m-d H:i:s'; az ennél régebbi zárolás beragadt
     * @param int|null $count Kimenet: a lezárt sorelemek száma (visszaigazolásokkal együtt)
     * @return array<string> Az érintett értesítések azonosítói (egyediek, NULL nélkül)
     */
    public function failStale(string $olderThan, ?int &$count = null): array
    {
        $stmt = $this->db->prepare(
            'SELECT id, notification_id
             FROM mail_queue
             WHERE status = :status
               AND (locked_at IS NULL OR locked_at < :older_than)'
        );
        $stmt->execute([
            ':status' => self::STATUS_SENDING,
            ':older_than' => $olderThan,
        ]);
        $stale = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Soronként, feltételesen: ha közben egy másik futás már lezárta,
        // azt nem írjuk felül, és nem is számoljuk.
        $fail = $this->db->prepare(
            'UPDATE mail_queue
             SET status = :failed, last_error = :error
             WHERE id = :id AND status = :sending'
        );

        $count = 0;
        $notificationIds = [];

        foreach ($stale as $row) {
            $fail->execute([
                ':failed' => self::STATUS_FAILED,
                ':error' => self::STALE_ERROR,
                ':id' => $row['id'],
                ':sending' => self::STATUS_SENDING,
            ]);

            if ($fail->rowCount() !== 1) {
                continue;
            }

            $count++;

            if ($row['notification_id'] !== null) {
                $notificationIds[$row['notification_id']] = true;
            }
        }

        return array_keys($notificationIds);
    }

    /**
     * Egy értesítés sorelemeinek száma állapotonként.
     *
     * @return array{pending:int, sending:int, sent:int, failed:int}
     */
    public function countByStatus(string $notificationId): array
    {
        return $this->progressByNotifications([$notificationId])[$notificationId];
    }

    /**
     * Egy értesítés legutóbbi sikertelen sorelemének hibaüzenete.
     *
     * A sikertelenség pillanatát nem tároljuk, ezért a zárolás ideje (amikor
     * a feldolgozó küldésre felvette) a sorrend alapja; zárolás nélküli sor
     * a legrégebbinek számít.
     */
    public function latestErrorForNotification(string $notificationId): ?string
    {
        $stmt = $this->db->prepare(
            'SELECT last_error
             FROM mail_queue
             WHERE notification_id = :notification_id
               AND status = :status
               AND last_error IS NOT NULL
             ORDER BY CASE WHEN locked_at IS NULL THEN 0 ELSE 1 END DESC,
                      locked_at DESC, created_at DESC, id DESC
             LIMIT 1'
        );
        $stmt->execute([
            ':notification_id' => $notificationId,
            ':status' => self::STATUS_FAILED,
        ]);

        $value = $stmt->fetchColumn();

        return $value !== false && $value !== null ? (string) $value : null;
    }

    /**
     * A legrégebbi függő sorelem előjegyzési ideje.
     *
     * Ha ez túl régi, a háttérfeldolgozó valószínűleg nem fut.
     */
    public function oldestPendingCreatedAt(): ?string
    {
        $stmt = $this->db->prepare(
            'SELECT MIN(created_at) FROM mail_queue WHERE status = :status'
        );
        $stmt->execute([':status' => self::STATUS_PENDING]);

        $value = $stmt->fetchColumn();

        return $value !== false && $value !== null ? (string) $value : null;
    }

    /**
     * Több értesítés haladása egyszerre, állapotonkénti darabszámokkal.
     *
     * Minden kért azonosító szerepel az eredményben; sorelem nélküli
     * értesítésnél minden darabszám 0.
     *
     * @param array<string> $notificationIds
     * @return array<string, array{pending:int, sending:int, sent:int, failed:int}>
     */
    public function progressByNotifications(array $notificationIds): array
    {
        $notificationIds = array_values(array_unique($notificationIds));

        if ($notificationIds === []) {
            return [];
        }

        $empty = array_fill_keys(self::STATUSES, 0);
        $result = array_fill_keys($notificationIds, $empty);

        $placeholders = implode(', ', array_fill(0, count($notificationIds), '?'));

        $stmt = $this->db->prepare(
            'SELECT notification_id, status, COUNT(*) AS cnt
             FROM mail_queue
             WHERE notification_id IN (' . $placeholders . ')
             GROUP BY notification_id, status'
        );
        $stmt->execute($notificationIds);

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (isset($result[$row['notification_id']][$row['status']])) {
                $result[$row['notification_id']][$row['status']] = (int) $row['cnt'];
            }
        }

        return $result;
    }

    /**
     * Foglalt-e már a kétszeres előjegyzés elleni kulcs.
     */
    private function dedupeKeyExists(string $dedupeKey): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM mail_queue WHERE dedupe_key = :dedupe_key');
        $stmt->execute([':dedupe_key' => $dedupeKey]);

        return $stmt->fetchColumn() !== false;
    }
}
