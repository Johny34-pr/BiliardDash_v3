<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\MailQueue;
use InvalidArgumentException;
use PDO;
use Throwable;

/**
 * A levélsor előjegyzése és háttérbeli kiküldése.
 *
 * A kérés útja csak az enqueueOne() / enqueueMany() metódust hívja: ezek
 * adatbázissorokat írnak, levelet nem küldenek. A kiküldést a percenként
 * futó feldolgozó végzi a processBatch() hívással.
 *
 * Legfeljebb egyszeri küldés: a sorelem a küldés ELŐTT 'sending' állapotba
 * kerül. Ha a feldolgozó küldés közben áll le, a sorelem beragad, és a
 * következő futás STALE_AFTER_SECONDS után sikertelennek jelöli, nem küldi
 * újra.
 *
 * Az értesítések lezárása (sent / failed az értesítés szintjén) a
 * NotificationService dolga. Hogy a két szolgáltatás ne függjön egymástól
 * körkörösen, a lezárást egy beinjektált hívható végzi
 * (callable(string $notificationId): void).
 */
class MailQueueService
{
    /** Ennyi másodperc után minősül beragadtnak egy 'sending' sorelem */
    public const STALE_AFTER_SECONDS = 600;

    /** A mail_queue.dedupe_key oszlop hossza */
    private const DEDUPE_KEY_MAX_LENGTH = 191;

    /** Hibaszöveg, ha a küldő nem adott okot */
    public const UNKNOWN_SEND_ERROR = 'Ismeretlen küldési hiba';

    private MailQueue $queue;

    /** @var (callable(string):void)|null */
    private $finalizer;

    /** @var callable():float Unix időbélyeg másodpercben (törttel) */
    private $clock;

    /**
     * @param (callable(string):void)|null $finalizer Az érintett értesítések lezárása
     * @param (callable():float)|null $clock Óra; alapértelmezés: microtime(true)
     */
    public function __construct(
        private PDO $db,
        private EmailService $emailService,
        ?callable $finalizer = null,
        ?callable $clock = null
    ) {
        $this->queue = new MailQueue($db);
        $this->finalizer = $finalizer;
        $this->clock = $clock ?? static fn (): float => microtime(true);
    }

    /**
     * Az értesítések lezárását végző hívható beállítása (vagy törlése).
     *
     * @param (callable(string):void)|null $finalizer
     */
    public function setFinalizer(?callable $finalizer): void
    {
        $this->finalizer = $finalizer;
    }

    /**
     * A legrégebbi függő sorelem előjegyzési ideje, vagy null, ha nincs.
     *
     * A szervezői lista ebből figyelmeztet, ha a háttérfeldolgozó
     * valószínűleg nem fut.
     */
    public function oldestPendingCreatedAt(): ?string
    {
        return $this->queue->oldestPendingCreatedAt();
    }

    /**
     * Egy levél előjegyzése a hívó által megadott kulccsal.
     *
     * @return bool true, ha bekerült; false, ha ezzel a kulccsal már előjegyezték
     * @throws InvalidArgumentException Üres címzettnél
     */
    public function enqueueOne(
        string $dedupeKey,
        string $to,
        string $subject,
        string $html,
        ?string $notificationId = null
    ): bool {
        $to = trim($to);

        if ($to === '') {
            throw new InvalidArgumentException('A címzett e-mail címe üres.');
        }

        return $this->queue->insertIgnoreDuplicate([
            'notification_id' => $notificationId,
            'dedupe_key' => $dedupeKey,
            'recipient' => $to,
            'subject' => $subject,
            'html' => $html,
            'created_at' => $this->timestamp(),
        ]);
    }

    /**
     * Egy körlevél előjegyzése a címzettlista minden egyedi címére.
     *
     * A címek összevetése kis- és nagybetűtől, valamint a szélső szóközöktől
     * függetlenül történik; az üres címeket kihagyja. A kulcs
     * 'n:{notificationId}:{cím kisbetűvel}', így az ismételt hívás nem
     * jegyez elő újra.
     *
     * Saját tranzakcióban fut, hacsak a hívó már nem nyitott egyet: ilyenkor
     * a külső tranzakció része, és hiba esetén a kivételt továbbengedi, hogy
     * a hívó gördítse vissza.
     *
     * @param array<string> $recipients
     * @return int Az újonnan előjegyzett sorelemek száma
     */
    public function enqueueMany(string $notificationId, array $recipients, string $subject, string $html): int
    {
        $unique = self::uniqueRecipients($recipients);

        if ($unique === []) {
            return 0;
        }

        $ownTransaction = !$this->db->inTransaction();

        if ($ownTransaction) {
            $this->db->beginTransaction();
        }

        try {
            $createdAt = $this->timestamp();
            $inserted = 0;

            foreach ($unique as $normalized => $address) {
                $added = $this->queue->insertIgnoreDuplicate([
                    'notification_id' => $notificationId,
                    'dedupe_key' => self::notificationKey($notificationId, $normalized),
                    'recipient' => $address,
                    'subject' => $subject,
                    'html' => $html,
                    'created_at' => $createdAt,
                ]);

                if ($added) {
                    $inserted++;
                }
            }

            if ($ownTransaction) {
                $this->db->commit();
            }

            return $inserted;
        } catch (Throwable $e) {
            if ($ownTransaction && $this->db->inTransaction()) {
                $this->db->rollBack();
            }

            throw $e;
        }
    }

    /**
     * Egy adag kiküldése.
     *
     * 1. A beragadt sorelemek lezárása sikertelenként.
     * 2. Legfeljebb $limit függő sorelem zárolása.
     * 3. Soronként küldés az EmailService::send()-del, és az eredmény
     *    rögzítése (hibánál a getLastError() szövegével).
     * 4. Ha az időkeret lejárt, új sorelemet nem küld, a zárolt, de el nem
     *    küldött sorelemeket visszaadja a sornak ('pending').
     * 5. Az érintett értesítések lezárása a beállított hívhatóval.
     *
     * Az időkeret a hívás kezdetétől számít; ha a küldés előtt eltelt idő
     * eléri a $timeBudgetSeconds értéket, a futás megáll.
     *
     * @return array{sent:int, failed:int, stale:int, released:int}
     */
    public function processBatch(int $limit, int $timeBudgetSeconds): array
    {
        $start = ($this->clock)();
        $result = ['sent' => 0, 'failed' => 0, 'stale' => 0, 'released' => 0];

        /** @var array<string, true> $affected értesítésazonosító => true */
        $affected = [];

        $staleCount = 0;
        $staleNotifications = $this->queue->failStale(
            $this->timestamp($start - self::STALE_AFTER_SECONDS),
            $staleCount
        );
        $result['stale'] = $staleCount;

        foreach ($staleNotifications as $notificationId) {
            $affected[$notificationId] = true;
        }

        $claimed = [];

        if ($limit > 0 && !$this->budgetExpired($start, $timeBudgetSeconds)) {
            $claimed = $this->queue->claimNext($limit, $this->timestamp($start));
        }

        // A még el nem indított, zárolt sorelemek; a finally ezeket adja
        // vissza a sornak, akár időkeret, akár váratlan hiba miatt áll meg.
        $unsent = [];

        foreach ($claimed as $item) {
            $unsent[$item['id']] = true;
        }

        try {
            foreach ($claimed as $item) {
                if ($this->budgetExpired($start, $timeBudgetSeconds)) {
                    break;
                }

                // A küldés előtt vesszük ki: ha a küldés közben áll le a
                // folyamat, a sorelem 'sending' marad, és beragadtként
                // lezárul, nem megy ki kétszer.
                unset($unsent[$item['id']]);

                if ($item['notification_id'] !== null) {
                    $affected[$item['notification_id']] = true;
                }

                try {
                    $ok = $this->emailService->send($item['recipient'], $item['subject'], $item['html']);
                    $error = $ok ? null : ($this->emailService->getLastError() ?? self::UNKNOWN_SEND_ERROR);
                } catch (Throwable $e) {
                    // Nem tudható biztosan, kiment-e; újra nem küldjük
                    $ok = false;
                    $error = $e->getMessage() !== '' ? $e->getMessage() : self::UNKNOWN_SEND_ERROR;
                    error_log('MailQueueService: küldési kivétel (' . $item['recipient'] . ') - ' . $error);
                }

                if ($ok) {
                    $this->queue->markSent($item['id'], $this->timestamp());
                    $result['sent']++;
                } else {
                    $this->queue->markFailed($item['id'], (string) $error);
                    $result['failed']++;
                }
            }
        } finally {
            if ($unsent !== []) {
                $result['released'] = $this->queue->releaseToPending(array_keys($unsent));
            }

            $this->finalizeNotifications(array_keys($affected));
        }

        return $result;
    }

    /**
     * Egyedi, nem üres címek, a normalizált (kisbetűs) cím szerint kulcsolva.
     * Ismétlődésnél az első előfordulás (levágott) alakja marad meg.
     *
     * @param array<mixed> $recipients
     * @return array<string, string> normalizált cím => címzett
     */
    private static function uniqueRecipients(array $recipients): array
    {
        $unique = [];

        foreach ($recipients as $recipient) {
            if (!is_string($recipient)) {
                continue;
            }

            $address = trim($recipient);

            if ($address === '') {
                continue;
            }

            $normalized = mb_strtolower($address, 'UTF-8');

            if (!isset($unique[$normalized])) {
                $unique[$normalized] = $address;
            }
        }

        return $unique;
    }

    /**
     * A körlevél sorelemének kulcsa: 'n:{notificationId}:{cím}'.
     *
     * A dedupe_key oszlop 191 karakteres; a ritka, nagyon hosszú címnél a cím
     * helyett annak SHA-1 lenyomata kerül a kulcsba, hogy az egyediség
     * akkor is megmaradjon.
     */
    private static function notificationKey(string $notificationId, string $normalizedAddress): string
    {
        $key = 'n:' . $notificationId . ':' . $normalizedAddress;

        if (strlen($key) <= self::DEDUPE_KEY_MAX_LENGTH) {
            return $key;
        }

        return 'n:' . $notificationId . ':sha1:' . sha1($normalizedAddress);
    }

    /**
     * @param array<string> $notificationIds
     */
    private function finalizeNotifications(array $notificationIds): void
    {
        if ($this->finalizer === null) {
            return;
        }

        foreach ($notificationIds as $notificationId) {
            try {
                ($this->finalizer)($notificationId);
            } catch (Throwable $e) {
                // Egy értesítés lezárásának hibája ne akassza meg a többi
                // értesítés lezárását, és ne tegye sikertelenné a már
                // rögzített küldési eredményeket.
                error_log('MailQueueService: értesítés lezárása sikertelen (' . $notificationId . ') - ' . $e->getMessage());
            }
        }
    }

    private function budgetExpired(float $start, int $timeBudgetSeconds): bool
    {
        return (($this->clock)() - $start) >= $timeBudgetSeconds;
    }

    private function timestamp(?float $time = null): string
    {
        return date('Y-m-d H:i:s', (int) floor($time ?? ($this->clock)()));
    }
}
