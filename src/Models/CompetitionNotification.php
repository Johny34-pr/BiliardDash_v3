<?php

declare(strict_types=1);

namespace App\Models;

use PDO;
use PDOException;
use Ramsey\Uuid\Uuid;

/**
 * Kiküldött versenyértesítések nyilvántartása.
 *
 * A tábla célja egyetlen dolog: megakadályozni, hogy ugyanaz az értesítés
 * kétszer menjen ki. Egy klubnál a kétszer megkapott körlevél zavaró, és a
 * kiküldés több helyről indulhat (szervezői gomb, ütemezett futtatás,
 * párhuzamos kérések).
 *
 * Ezért a (competition_id, kind) páron UNIQUE kulcs áll, és a foglalás
 * ELŐBB történik, mint a küldés: aki be tudja szúrni a sort, az jegyez elő.
 * Aki ütközik, az tudja, hogy valaki más már elvégezte - kivéve, ha az
 * értesítés 'failed' állapotú, mert azt a szervező újraindíthatja.
 *
 * Állapotok: queued -> sent | failed. Minden új időbélyeg PHP-ból,
 * paraméterként érkezik, hogy a lekérdezések SQLite-on is fussanak.
 */
class CompetitionNotification
{
    /** Új versenykiírás */
    public const KIND_ANNOUNCED = 'announced';

    /** Megnyílt a nevezés */
    public const KIND_REGISTRATION_OPEN = 'registration_open';

    /** A levelek a sorban várnak, a háttérfeldolgozó küldi őket */
    public const STATUS_QUEUED = 'queued';

    /** Lezárva, legalább egy levél kiment */
    public const STATUS_SENT = 'sent';

    /** Lezárva, egyetlen levél sem ment ki; újra előjegyezhető */
    public const STATUS_FAILED = 'failed';

    /** Az állapotlekérdezések közös oszloplistája */
    private const STATUS_COLUMNS =
        'id, kind, status, queued_count, recipient_count, failed_count, last_error, sent_at';

    public function __construct(private PDO $db)
    {
    }

    /**
     * A kiküldés jogának lefoglalása.
     *
     * Új értesítésnél 'queued' állapotú sort szúr be, és annak azonosítóját
     * adja vissza. Ütközésnél (a pár már létezik) csak a 'failed' állapotú
     * sort foglalja újra: az állapot feltételes UPDATE-tel 'queued' lesz, a
     * korábbi kísérlet sorelemei törlődnek, és a meglévő azonosító a
     * visszatérési érték. 'queued' vagy 'sent' állapotnál null: az értesítés
     * már elő van jegyezve vagy kiment.
     *
     * A PDOException elkapása itt szándékos: az ütközés NEM hiba, hanem a
     * várt működés. Más adatbázishibát viszont nem nyelünk el csendben,
     * ezért csak az egyediségi ütközést kezeljük foglaltként.
     *
     * @return string|null Az értesítés azonosítója, vagy null, ha nem foglalható
     */
    public function claim(string $competitionId, string $kind): ?string
    {
        $id = Uuid::uuid4()->toString();

        try {
            $stmt = $this->db->prepare(
                'INSERT INTO competition_notifications (id, competition_id, kind, status, sent_at)
                 VALUES (:id, :competition_id, :kind, :status, NULL)'
            );
            $stmt->execute([
                ':id' => $id,
                ':competition_id' => $competitionId,
                ':kind' => $kind,
                ':status' => self::STATUS_QUEUED,
            ]);

            return $id;
        } catch (PDOException $e) {
            // 23000 = integrity constraint violation (MySQL és SQLite is ezt adja)
            if ($e->getCode() !== '23000') {
                throw $e;
            }
        }

        return $this->reclaimFailed($competitionId, $kind);
    }

    /**
     * Az előjegyzett levelek számának rögzítése.
     */
    public function markQueued(string $id, int $count): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE competition_notifications SET queued_count = :count WHERE id = :id'
        );

        return $stmt->execute([':count' => $count, ':id' => $id]);
    }

    /**
     * Az értesítés lezárása a sorelemek valós eredményével.
     *
     * Ha legalább egy levél kiment, az állapot 'sent', különben 'failed', és
     * ez utóbbi újra előjegyezhető (claim()).
     *
     * @param string $now 'Y-m-d H:i:s'
     */
    public function finalize(string $id, int $sent, int $failed, ?string $error, string $now): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE competition_notifications
             SET recipient_count = :sent,
                 failed_count = :failed,
                 status = :status,
                 last_error = :error,
                 sent_at = :now
             WHERE id = :id'
        );

        return $stmt->execute([
            ':sent' => $sent,
            ':failed' => $failed,
            ':status' => $sent > 0 ? self::STATUS_SENT : self::STATUS_FAILED,
            ':error' => $error,
            ':now' => $now,
            ':id' => $id,
        ]);
    }

    /**
     * A kiküldés eredményének rögzítése a lefoglalt soron (szinkron küldés).
     *
     * A régi, kérésen belüli küldés lezárása: a claim() 'queued' állapotú
     * sorát 'sent'-re állítja, hogy az állapot a darabszámokkal összhangban
     * legyen.
     */
    public function recordResult(string $id, int $recipientCount, int $failedCount): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE competition_notifications
             SET recipient_count = :recipient_count,
                 failed_count = :failed_count,
                 status = :status,
                 sent_at = :now
             WHERE id = :id'
        );

        return $stmt->execute([
            ':recipient_count' => $recipientCount,
            ':failed_count' => $failedCount,
            ':status' => self::STATUS_SENT,
            ':now' => date('Y-m-d H:i:s'),
            ':id' => $id,
        ]);
    }

    /**
     * Egy foglalás visszavonása.
     *
     * Akkor kell, ha a foglalás megtörtént, de a küldés érdemben el sem
     * indult (például nincs egyetlen címzett sem). Enélkül az értesítés
     * örökre kiküldöttnek látszana, holott senki nem kapta meg.
     */
    public function release(string $id): bool
    {
        $stmt = $this->db->prepare('DELETE FROM competition_notifications WHERE id = :id');

        return $stmt->execute([':id' => $id]);
    }

    /**
     * Egy verseny értesítései: fajta => az értesítés állapota és darabszámai.
     *
     * @return array<string, array{id:string, status:string, queued_count:int, recipient_count:int, failed_count:int, last_error:?string, sent_at:?string}>
     */
    public function findByCompetition(string $competitionId): array
    {
        $stmt = $this->db->prepare(
            'SELECT ' . self::STATUS_COLUMNS . '
             FROM competition_notifications
             WHERE competition_id = :competition_id'
        );
        $stmt->execute([':competition_id' => $competitionId]);

        $result = [];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $result[$row['kind']] = $this->mapStatusRow($row);
        }

        return $result;
    }

    /**
     * Több verseny értesítési állapota egyszerre.
     *
     * A szervezői versenylista ebből tudja soronként kiírni, melyik értesítés
     * milyen állapotban van - versenyenkénti külön lekérdezés nélkül. Egy
     * fajta kulcsa csak akkor szerepel, ha az értesítésnek van sora (bármilyen
     * állapotban).
     *
     * @param array<string> $competitionIds
     * @return array<string, array<string, array{id:string, status:string, queued_count:int, recipient_count:int, failed_count:int, last_error:?string, sent_at:?string}>>
     *     verseny => fajta => állapot
     */
    public function findKindsByCompetitions(array $competitionIds): array
    {
        if ($competitionIds === []) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($competitionIds), '?'));

        $stmt = $this->db->prepare(
            'SELECT competition_id, ' . self::STATUS_COLUMNS . '
             FROM competition_notifications
             WHERE competition_id IN (' . $placeholders . ')'
        );
        $stmt->execute(array_values($competitionIds));

        $result = [];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $result[$row['competition_id']][$row['kind']] = $this->mapStatusRow($row);
        }

        return $result;
    }

    /**
     * Versenyek, amelyeknél a nevezés MÁR megnyílt, de az értesítés még nem
     * ment ki.
     *
     * Ez az ütemezett (cron) és a kézi kiküldés listája. Feltételek:
     *
     *   - a nyitódátum már elmúlt (vagy nincs is megadva, tehát azonnal nyitott),
     *   - a nevezési határidő még nem járt le - lejárt versenyre értesíteni
     *     félrevezető lenne,
     *   - és még nincs 'registration_open' bejegyzés.
     *
     * @return array<array{id:string, name:string, date:string, venue:string, registration_deadline:string, registration_opens_at:?string}>
     */
    public function findDueForRegistrationOpen(): array
    {
        $stmt = $this->db->prepare(
            "SELECT c.id, c.name, c.date, c.venue, c.registration_deadline, c.registration_opens_at
             FROM competitions c
             LEFT JOIN competition_notifications n
                    ON n.competition_id = c.id AND n.kind = :kind
             WHERE n.id IS NULL
               AND c.registration_deadline > NOW()
               AND (c.registration_opens_at IS NULL OR c.registration_opens_at <= NOW())
             ORDER BY c.date ASC"
        );
        $stmt->execute([':kind' => self::KIND_REGISTRATION_OPEN]);

        return $stmt->fetchAll();
    }

    /**
     * Egy sikertelen értesítés újrafoglalása.
     *
     * A feltételes UPDATE (WHERE status = 'failed') dönti el, ki foglal: két
     * párhuzamos kérés közül csak az egyiknél érint 1 sort. A régi kísérlet
     * sorelemei és darabszámai törlődnek, hogy az új előjegyzés tiszta lappal
     * induljon (a sorelemek dedupe kulcsa az értesítés azonosítójára épül).
     */
    private function reclaimFailed(string $competitionId, string $kind): ?string
    {
        $ownTransaction = !$this->db->inTransaction();

        if ($ownTransaction) {
            $this->db->beginTransaction();
        }

        try {
            $update = $this->db->prepare(
                'UPDATE competition_notifications
                 SET status = :queued,
                     last_error = NULL,
                     sent_at = NULL,
                     queued_count = 0,
                     recipient_count = 0,
                     failed_count = 0
                 WHERE competition_id = :competition_id AND kind = :kind AND status = :failed'
            );
            $update->execute([
                ':queued' => self::STATUS_QUEUED,
                ':competition_id' => $competitionId,
                ':kind' => $kind,
                ':failed' => self::STATUS_FAILED,
            ]);

            if ($update->rowCount() !== 1) {
                if ($ownTransaction) {
                    $this->db->rollBack();
                }

                return null;
            }

            $select = $this->db->prepare(
                'SELECT id FROM competition_notifications
                 WHERE competition_id = :competition_id AND kind = :kind'
            );
            $select->execute([':competition_id' => $competitionId, ':kind' => $kind]);
            $id = (string) $select->fetchColumn();

            $this->db->prepare('DELETE FROM mail_queue WHERE notification_id = :id')
                ->execute([':id' => $id]);

            if ($ownTransaction) {
                $this->db->commit();
            }

            return $id;
        } catch (\Throwable $e) {
            if ($ownTransaction && $this->db->inTransaction()) {
                $this->db->rollBack();
            }

            throw $e;
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array{id:string, status:string, queued_count:int, recipient_count:int, failed_count:int, last_error:?string, sent_at:?string}
     */
    private function mapStatusRow(array $row): array
    {
        return [
            'id' => (string) $row['id'],
            'status' => (string) $row['status'],
            'queued_count' => (int) $row['queued_count'],
            'recipient_count' => (int) $row['recipient_count'],
            'failed_count' => (int) $row['failed_count'],
            'last_error' => $row['last_error'] !== null ? (string) $row['last_error'] : null,
            'sent_at' => $row['sent_at'] !== null ? (string) $row['sent_at'] : null,
        ];
    }
}
