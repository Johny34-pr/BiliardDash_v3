<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\CompetitionNotification;
use App\Models\MailQueue;
use App\Models\User;
use PDO;
use Throwable;

/**
 * Körlevelek a klub tagjainak.
 *
 * Két értesítés van, és a kettő más pillanatban érdekes:
 *
 *   - Versenykiírás: amikor a szervező meghirdet egy versenyt. A tag ebből
 *     tudja, hogy lesz verseny, és mikor nyílik a nevezés.
 *   - Nevezés indulása: amikor a nevezési időablak megnyílik. Ez a tényleges
 *     cselekvésre hívás, ezért külön levél - a kiírás jellemzően hetekkel
 *     korábban megy ki.
 *
 * A KÉTSZERES KIKÜLDÉS ELLENI VÉDELEM az adatbázisban van, nem itt: a
 * competition_notifications tábla (competition_id, kind) párja egyedi, és a
 * foglalás ELŐBB történik, mint az előjegyzés. Így akkor sem megy ki kétszer,
 * ha a szervező rákattint a gombra, miközben az ütemezett futtatás is elindul.
 *
 * A szolgáltatás levelet NEM küld: a leveleket a levélsorba (mail_queue)
 * jegyzi elő, és a kérés azonnal visszatér. A kiküldést a percenként futó
 * háttérfeldolgozó végzi (MailQueueService::processBatch()), amely a végén
 * a finalize() metódussal rögzíti az értesítés valós eredményét.
 */
class NotificationService
{
    /** Kihagyás oka: nincs címzett */
    public const REASON_NO_RECIPIENTS = 'Nincs regisztrált tag, akinek ki lehetne küldeni.';

    /** Kihagyás oka: az értesítés már elő van jegyezve vagy kiment */
    public const REASON_ALREADY_QUEUED = 'Ez az értesítés már elő van jegyezve vagy kiment.';

    /** Hiba oka: az előjegyzés adatbázishibán elakadt */
    public const REASON_ENQUEUE_FAILED = 'Az értesítés előjegyzése nem sikerült (adatbázishiba). '
        . 'Semmi nem került a levélsorba, az értesítés később újra elindítható.';

    /** Az értesítés lezárásának oka, ha egyetlen sorelem sem tartozott hozzá */
    public const REASON_NOTHING_QUEUED = 'Az értesítéshez nem tartozott előjegyzett levél.';

    private CompetitionNotification $notificationModel;
    private User $userModel;
    private MailQueue $mailQueue;
    private MailQueueService $mailQueueService;

    /**
     * @param MailQueueService|null $mailQueueService Az előjegyzést végző
     *     szolgáltatás. Ha nincs megadva, ugyanazzal a kapcsolattal és
     *     küldővel készül, és az értesítések lezárását ez a példány végzi.
     *     Megadott példány lezáró hívhatóját nem írjuk felül.
     */
    public function __construct(
        private PDO $db,
        private EmailService $emailService,
        ?MailQueueService $mailQueueService = null
    ) {
        $this->notificationModel = new CompetitionNotification($db);
        $this->userModel = new User($db);
        $this->mailQueue = new MailQueue($db);
        $this->mailQueueService = $mailQueueService
            ?? new MailQueueService($db, $emailService, $this->finalize(...));
    }

    /**
     * A levélsor szolgáltatása, a háttérfeldolgozónak (processBatch()).
     */
    public function getMailQueueService(): MailQueueService
    {
        return $this->mailQueueService;
    }

    /**
     * Értesítés előjegyzése az új versenykiírásról.
     *
     * @param array<string, mixed> $competition
     * @return array{queued:int, skipped:bool, reason:?string}
     */
    public function notifyAnnounced(array $competition): array
    {
        return $this->enqueue(
            $competition,
            CompetitionNotification::KIND_ANNOUNCED,
            'Új verseny: ' . $competition['name'],
            $this->buildAnnouncedBody($competition)
        );
    }

    /**
     * Értesítés előjegyzése arról, hogy megnyílt a nevezés.
     *
     * @param array<string, mixed> $competition
     * @return array{queued:int, skipped:bool, reason:?string}
     */
    public function notifyRegistrationOpen(array $competition): array
    {
        return $this->enqueue(
            $competition,
            CompetitionNotification::KIND_REGISTRATION_OPEN,
            'Megnyílt a nevezés: ' . $competition['name'],
            $this->buildRegistrationOpenBody($competition)
        );
    }

    /**
     * Minden olyan versenyről előjegyzi a nevezésindítási értesítést,
     * amelynél a nevezés már megnyílt, de az értesítésnek még nincs sora.
     *
     * Erre azért van szükség, mert a nevezés megnyílása IDŐPONT, nem
     * felhasználói művelet: nincs kérés, amihez hozzá lehetne kötni. A
     * háttérfeldolgozó minden futáskor meghívja; a hívás csak előjegyez,
     * ezért a szervezői felületről is gyors.
     *
     * A kihagyott versenyek (nincs címzett, közben más jegyezte elő) és az
     * adatbázishibán elakadt előjegyzések nem szerepelnek az eredményben.
     *
     * @return array<array{competition:string, queued:int}>
     */
    public function enqueueDueRegistrationOpenNotices(): array
    {
        $results = [];

        foreach ($this->notificationModel->findDueForRegistrationOpen() as $competition) {
            $result = $this->notifyRegistrationOpen($competition);

            if ($result['skipped'] || $result['queued'] === 0) {
                continue;
            }

            $results[] = [
                'competition' => $competition['name'],
                'queued' => $result['queued'],
            ];
        }

        return $results;
    }

    /**
     * Egy értesítés lezárása, ha minden sorelemének van végállapota.
     *
     * Amíg van függő ('pending') vagy küldés alatti ('sending') sorelem, nem
     * tesz semmit. Utána a sorelemek valós eredményét rögzíti: legalább egy
     * kiment levélnél 'sent', különben 'failed' a legutóbbi hibaüzenettel,
     * és az utóbbi újra előjegyezhető.
     *
     * A MailQueueService::processBatch() hívja minden érintett értesítésre.
     *
     * @return bool true, ha az értesítés lezárult
     */
    public function finalize(string $notificationId): bool
    {
        $counts = $this->mailQueue->countByStatus($notificationId);

        if ($counts[MailQueue::STATUS_PENDING] > 0 || $counts[MailQueue::STATUS_SENDING] > 0) {
            return false;
        }

        $sent = $counts[MailQueue::STATUS_SENT];
        $failed = $counts[MailQueue::STATUS_FAILED];
        $error = null;

        if ($sent === 0) {
            $error = $this->mailQueue->latestErrorForNotification($notificationId)
                ?? ($failed > 0 ? MailQueueService::UNKNOWN_SEND_ERROR : self::REASON_NOTHING_QUEUED);
        }

        return $this->notificationModel->finalize(
            $notificationId,
            $sent,
            $failed,
            $error,
            date('Y-m-d H:i:s')
        );
    }

    /**
     * Több verseny értesítési állapota, a szervezői listához.
     *
     * Előjegyzett ('queued') értesítésnél a 'sent' és 'failed' a levélsor
     * eddigi haladása (x / queued kész), lezárt értesítésnél a rögzített
     * végeredmény. Egy fajta kulcsa csak akkor szerepel, ha az értesítésnek
     * van sora.
     *
     * @param array<string> $competitionIds
     * @return array<string, array<string, array{status:string, queued:int, sent:int, failed:int, last_error:?string}>>
     *     verseny => fajta => állapot
     */
    public function getStatuses(array $competitionIds): array
    {
        $rows = $this->notificationModel->findKindsByCompetitions(array_values($competitionIds));

        $queuedIds = [];

        foreach ($rows as $kinds) {
            foreach ($kinds as $row) {
                if ($row['status'] === CompetitionNotification::STATUS_QUEUED) {
                    $queuedIds[] = $row['id'];
                }
            }
        }

        $progress = $this->mailQueue->progressByNotifications($queuedIds);

        $result = [];

        foreach ($rows as $competitionId => $kinds) {
            foreach ($kinds as $kind => $row) {
                $isQueued = $row['status'] === CompetitionNotification::STATUS_QUEUED;

                $result[$competitionId][$kind] = [
                    'status' => $row['status'],
                    'queued' => $row['queued_count'],
                    'sent' => $isQueued
                        ? $progress[$row['id']][MailQueue::STATUS_SENT]
                        : $row['recipient_count'],
                    'failed' => $isQueued
                        ? $progress[$row['id']][MailQueue::STATUS_FAILED]
                        : $row['failed_count'],
                    'last_error' => $row['last_error'],
                ];
            }
        }

        return $result;
    }

    /**
     * A címzettek száma - a szervezői felület ebből írja ki, hány tagnak
     * megy majd ki a levél.
     */
    public function countRecipients(): int
    {
        return count($this->userModel->findAllForMailing());
    }

    /**
     * Az előjegyzés közös menete: címzettek, foglalás, levélsor.
     *
     * A foglalás, a sorelemek beírása és az előjegyzett darabszám rögzítése
     * egy tranzakcióban történik. Adatbázishibánál a tranzakció
     * visszagördül, a foglalás törlődik, és a hívó hibás eredményt kap -
     * kivétel nem jut ki, hogy a szervezői kérés ne 500-zal végződjön.
     *
     * @param array<string, mixed> $competition
     * @return array{queued:int, skipped:bool, reason:?string}
     */
    private function enqueue(array $competition, string $kind, string $subject, string $body): array
    {
        $notificationId = null;
        $ownTransaction = false;

        try {
            $recipients = array_column($this->userModel->findAllForMailing(), 'email');

            if ($recipients === []) {
                return self::skipped(self::REASON_NO_RECIPIENTS);
            }

            // A tartalom egyszer készül el, és minden sorelem ugyanezt kapja
            $html = $this->emailService->wrapHtml($subject, $body);

            $ownTransaction = !$this->db->inTransaction();

            if ($ownTransaction) {
                $this->db->beginTransaction();
            }

            // Foglalás: aki be tudja szúrni (vagy a 'failed' sort újra
            // lefoglalni), az jegyez elő. Ütközésnél valaki más már megtette.
            $notificationId = $this->notificationModel->claim((string) $competition['id'], $kind);

            if ($notificationId === null) {
                if ($ownTransaction) {
                    $this->db->commit();
                }

                return self::skipped(self::REASON_ALREADY_QUEUED);
            }

            $queued = $this->mailQueueService->enqueueMany($notificationId, $recipients, $subject, $html);

            if ($queued === 0) {
                // Csak üres címek voltak: nincs kinek küldeni
                $this->notificationModel->release($notificationId);

                if ($ownTransaction) {
                    $this->db->commit();
                }

                return self::skipped(self::REASON_NO_RECIPIENTS);
            }

            $this->notificationModel->markQueued($notificationId, $queued);

            if ($ownTransaction) {
                $this->db->commit();
            }

            return ['queued' => $queued, 'skipped' => false, 'reason' => null];
        } catch (Throwable $e) {
            if ($ownTransaction && $this->db->inTransaction()) {
                $this->db->rollBack();
            }

            error_log(
                '[NotificationService] ' . $kind . ' előjegyzése sikertelen ('
                . ($competition['id'] ?? '?') . '): ' . $e->getMessage()
            );

            if ($notificationId !== null) {
                $this->releaseUnfinishedClaim((string) $competition['id'], $kind, $notificationId);
            }

            return ['queued' => 0, 'skipped' => false, 'reason' => self::REASON_ENQUEUE_FAILED];
        }
    }

    /**
     * Az elakadt előjegyzés foglalásának törlése.
     *
     * A saját tranzakció visszagördítése után az új foglalás már nem létezik,
     * az újrafoglalt sor pedig visszakapja a korábbi 'failed' állapotát és
     * sorelemeit - ezeket nem töröljük. Ha a sor 'queued' állapotban maradt
     * (például mert a hívó külső tranzakciója nem gördült vissza), töröljük,
     * hogy az értesítés újra indítható legyen.
     */
    private function releaseUnfinishedClaim(string $competitionId, string $kind, string $notificationId): void
    {
        try {
            $current = $this->notificationModel->findByCompetition($competitionId)[$kind] ?? null;

            if ($current !== null
                && $current['id'] === $notificationId
                && $current['status'] === CompetitionNotification::STATUS_QUEUED
            ) {
                $this->notificationModel->release($notificationId);
            }
        } catch (Throwable $e) {
            error_log(
                '[NotificationService] A foglalás törlése sikertelen (' . $notificationId . '): '
                . $e->getMessage()
            );
        }
    }

    /**
     * @return array{queued:int, skipped:bool, reason:?string}
     */
    private static function skipped(string $reason): array
    {
        return ['queued' => 0, 'skipped' => true, 'reason' => $reason];
    }

    /**
     * A versenykiírás levelének törzse.
     *
     * @param array<string, mixed> $competition
     */
    private function buildAnnouncedBody(array $competition): string
    {
        $name = $this->escape($competition['name']);
        $date = $this->formatDate($competition['date']);
        $venue = $this->escape($competition['venue']);
        $deadline = $this->formatDateTime($competition['registration_deadline']);
        $url = siteUrl('/nevezes/' . $competition['id']);

        $opensAt = $competition['registration_opens_at'] ?? null;

        // A nevezés vagy azonnal nyitott, vagy egy megadott időpontban nyílik.
        // A kettő más cselekvést kíván a tagtól, ezért más a záró bekezdés.
        $openingBlock = $opensAt !== null && $opensAt !== ''
            ? '<p>A nevezés <strong>' . $this->formatDateTime($opensAt)
                . '</strong> időpontban nyílik meg. Akkor újra írunk, hogy ne maradj le róla.</p>'
            : '<p>A nevezés már nyitva van, a lenti hivatkozáson leadhatod.</p>';

        return <<<HTML
<p style="font-size: 16px;">Kedves Sporttárs!</p>

<p>Új versenyt hirdettünk meg:</p>

<div style="background-color: #f0fdf4; border: 1px solid #bbf7d0; border-radius: 6px; padding: 15px; margin: 20px 0;">
    <h2 style="margin: 0 0 10px; font-size: 18px; color: #166534;">{$name}</h2>
    <table style="width: 100%; border-collapse: collapse;">
        <tr>
            <td style="padding: 5px 10px 5px 0; font-weight: bold; vertical-align: top;">Időpont:</td>
            <td style="padding: 5px 0;">{$date}</td>
        </tr>
        <tr>
            <td style="padding: 5px 10px 5px 0; font-weight: bold; vertical-align: top;">Helyszín:</td>
            <td style="padding: 5px 0;">{$venue}</td>
        </tr>
        <tr>
            <td style="padding: 5px 10px 5px 0; font-weight: bold; vertical-align: top;">Nevezési határidő:</td>
            <td style="padding: 5px 0;">{$deadline}</td>
        </tr>
    </table>
</div>

{$openingBlock}

<p style="margin: 25px 0;">
    <a href="{$url}" style="display: inline-block; background-color: #166534; color: #ffffff; text-decoration: none; padding: 12px 24px; border-radius: 6px; font-weight: bold;">
        Verseny megnyitása
    </a>
</p>

<p style="color: #6b7280; font-size: 14px;">A nevezéshez a fiókodba kell belépned. Mindenki a saját nevében nevez; ha valakinek nincs fiókja, a versenyszervező tudja felvenni a nevezők közé.</p>
HTML;
    }

    /**
     * A nevezésindítási levél törzse.
     *
     * @param array<string, mixed> $competition
     */
    private function buildRegistrationOpenBody(array $competition): string
    {
        $name = $this->escape($competition['name']);
        $date = $this->formatDate($competition['date']);
        $venue = $this->escape($competition['venue']);
        $deadline = $this->formatDateTime($competition['registration_deadline']);
        $url = siteUrl('/nevezes/' . $competition['id']);

        return <<<HTML
<p style="font-size: 16px;">Kedves Sporttárs!</p>

<p>Megnyílt a nevezés a következő versenyre:</p>

<div style="background-color: #f0fdf4; border: 1px solid #bbf7d0; border-radius: 6px; padding: 15px; margin: 20px 0;">
    <h2 style="margin: 0 0 10px; font-size: 18px; color: #166534;">{$name}</h2>
    <table style="width: 100%; border-collapse: collapse;">
        <tr>
            <td style="padding: 5px 10px 5px 0; font-weight: bold; vertical-align: top;">Időpont:</td>
            <td style="padding: 5px 0;">{$date}</td>
        </tr>
        <tr>
            <td style="padding: 5px 10px 5px 0; font-weight: bold; vertical-align: top;">Helyszín:</td>
            <td style="padding: 5px 0;">{$venue}</td>
        </tr>
    </table>
</div>

<div style="background-color: #fffbeb; border: 1px solid #fde68a; border-radius: 6px; padding: 15px; margin: 20px 0;">
    <p style="margin: 0;">A nevezés <strong>{$deadline}</strong> időpontig tart.</p>
</div>

<p style="margin: 25px 0;">
    <a href="{$url}" style="display: inline-block; background-color: #166534; color: #ffffff; text-decoration: none; padding: 12px 24px; border-radius: 6px; font-weight: bold;">
        Nevezés leadása
    </a>
</p>

<p style="color: #6b7280; font-size: 14px;">A nevezésedet a fiókodban a határidő lejártáig visszavonhatod.</p>
HTML;
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }

    private function formatDate(string $value): string
    {
        return date('Y. m. d.', strtotime($value));
    }

    private function formatDateTime(string $value): string
    {
        return date('Y. m. d. H:i', strtotime($value));
    }
}
