<?php
/**
 * Admin versenyek listája
 *
 * A táblázat mobilon vízszintesen görgethető (.table-scroll), így nem
 * keletkezik vízszintes oldalgörgetés (Requirement 7.1).
 *
 * @var array       $competitions         Versenyek tömbje
 * @var array       $notificationStatuses Verseny => fajta => {status, queued, sent, failed, last_error}
 * @var string|null $oldestPendingAt      A legrégebbi függő sorelem létrehozása (Y-m-d H:i:s)
 * @var int         $recipientCount       Hány tag kapná meg a körlevelet
 */
use App\Models\CompetitionNotification;

$now = new DateTimeImmutable();
$notificationStatuses = $notificationStatuses ?? [];
$recipientCount = (int) ($recipientCount ?? 0);

// Ha a legrégebbi függő levél 10 percnél régebben vár, a percenként futó
// háttérfeldolgozó (cron) valószínűleg nincs beállítva vagy leállt
$queueStalledSince = null;

if (!empty($oldestPendingAt)) {
    $oldestPending = new DateTimeImmutable($oldestPendingAt);

    if ($oldestPending < $now->modify('-10 minutes')) {
        $queueStalledSince = $oldestPending;
    }
}

/**
 * Egy értesítés állapotjelvénye. Csak akkor ír ki valamit, ha az
 * értesítésnek van állapota (előjegyezve, kiküldve vagy sikertelen).
 *
 * @param array|null $status A getStatuses() egy eleme
 * @param string     $label  Az értesítés rövid neve (Kiírás, Nevezés)
 */
$renderNotificationStatus = static function (?array $status, string $label): void {
    if ($status === null) {
        return;
    }

    $queued = (int) ($status['queued'] ?? 0);
    $sentCount = (int) ($status['sent'] ?? 0);
    $failedCount = (int) ($status['failed'] ?? 0);

    switch ($status['status'] ?? '') {
        case CompetitionNotification::STATUS_QUEUED:
            ?>
            <span class="badge badge-gold tabular-nums" title="A levelek a háttérben mennek ki">
                <?= e($label) ?>: előjegyezve (<?= $sentCount + $failedCount ?>/<?= $queued ?>)
            </span>
            <?php
            break;

        case CompetitionNotification::STATUS_SENT:
            ?>
            <span class="badge badge-green tabular-nums">
                <?= e($label) ?> kiküldve (<?= $sentCount ?><?= $failedCount > 0 ? ', ' . $failedCount . ' sikertelen' : '' ?>)
            </span>
            <?php
            break;

        case CompetitionNotification::STATUS_FAILED:
            $error = trim((string) ($status['last_error'] ?? ''));
            ?>
            <span class="badge badge-red"><?= e($label) ?>: sikertelen</span>
            <?php if ($error !== ''): ?>
                <span class="block text-xs text-sand-500 max-w-sm" title="<?= e($error) ?>">
                    <?= e(mb_strimwidth($error, 0, 160, '…')) ?>
                </span>
            <?php endif; ?>
            <?php
            break;
    }
};

/**
 * Küldés (vagy sikertelen értesítésnél újraküldés) űrlap
 */
$renderSendForm = static function (string $competitionId, string $kind, string $buttonLabel, string $confirm): void {
    ?>
    <form method="POST" action="/admin/versenyek/<?= e($competitionId) ?>/ertesites"
          data-confirm="<?= e($confirm) ?>">
        <input type="hidden" name="kind" value="<?= e($kind) ?>">
        <button type="submit" class="btn btn-ghost btn-sm"><?= e($buttonLabel) ?></button>
    </form>
    <?php
};
?>
<header class="flex flex-wrap items-end justify-between gap-4 mb-7">
    <div>
        <p class="eyebrow mb-2">Események</p>
        <h1 class="text-2xl md:text-3xl font-bold tracking-tightest text-billiard-green-900">Versenyek kezelése</h1>
        <?php if (!empty($competitions)): ?>
            <p class="text-sand-500 mt-1"><?= count($competitions) ?> verseny</p>
        <?php endif; ?>
    </div>
    <a href="/admin/versenyek/uj" class="btn btn-primary">
        <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" d="M12 6v12m6-6H6"/>
        </svg>
        Új verseny
    </a>
</header>

<?php if ($queueStalledSince !== null): ?>
    <div class="alert alert-warning mb-7" role="alert">
        <svg fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m-9.303 3.376c-.866 1.5.217 3.374 1.948 3.374h14.71c1.73 0 2.813-1.874 1.948-3.374L13.949 3.378c-.866-1.5-3.032-1.5-3.898 0L2.697 16.126zM12 15.75h.007v.008H12v-.008z"/>
        </svg>
        <div class="text-sm">
            <p class="alert-title mb-0.5">A háttérben futó levélküldő valószínűleg nem fut</p>
            <p>
                A legrégebbi kiküldésre váró levél
                <time datetime="<?= e($queueStalledSince->format('Y-m-d H:i:s')) ?>"><?= $queueStalledSince->format('Y. m. d. H:i') ?></time>
                óta vár. A leveleket egy percenként futó ütemezett feladat (cron) küldi ki:
                <code>php tools/process-mail-queue.php</code>. Ellenőrizd a tárhely
                kezelőfelületén, hogy ez be van-e állítva.
            </p>
        </div>
    </div>
<?php endif; ?>

<?php if (empty($competitions)): ?>
    <div class="empty-state">
        <span class="empty-state-icon">
            <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="1.6" viewBox="0 0 24 24" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="M6.75 3v2.25M17.25 3v2.25M3 18.75V7.5a2.25 2.25 0 012.25-2.25h13.5A2.25 2.25 0 0121 7.5v11.25m-18 0A2.25 2.25 0 005.25 21h13.5A2.25 2.25 0 0021 18.75m-18 0v-7.5A2.25 2.25 0 015.25 9h13.5A2.25 2.25 0 0121 11.25v7.5"/>
            </svg>
        </span>
        <p class="font-semibold text-sand-900">Még nincsenek versenyek</p>
        <p class="text-sm text-sand-500 mt-1 max-w-sm">Hozd létre az első versenyt, hogy megnyílhasson a nevezés.</p>
        <a href="/admin/versenyek/uj" class="btn btn-primary btn-sm mt-6">Első verseny létrehozása</a>
    </div>

<?php else: ?>
    <div class="card overflow-hidden">
        <div class="table-scroll">
            <table class="admin-table">
                <thead>
                    <tr>
                        <th scope="col">Verseny</th>
                        <th scope="col">Dátum</th>
                        <th scope="col">Helyszín</th>
                        <th scope="col">Nevezés nyitása</th>
                        <th scope="col">Nevezési határidő</th>
                        <th scope="col" class="text-center">Nevezők</th>
                        <th scope="col">Értesítés</th>
                        <th scope="col" class="text-right">Műveletek</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($competitions as $competition): ?>
                        <?php
                        // Nyitódátum nélkül a nevezés a kiírástól nyitott
                        $opensAt = !empty($competition['registration_opens_at'])
                            ? new DateTimeImmutable($competition['registration_opens_at'])
                            : null;
                        $notYetOpen = $opensAt !== null && $opensAt > $now;
                        $deadlinePassed = new DateTimeImmutable($competition['registration_deadline']) <= $now;
                        $isOpen = !$notYetOpen && !$deadlinePassed;

                        // A két körlevél állapota (null: még nem volt előjegyezve)
                        $statuses = $notificationStatuses[$competition['id']] ?? [];
                        $announcedStatus = $statuses[CompetitionNotification::KIND_ANNOUNCED] ?? null;
                        $openStatus = $statuses[CompetitionNotification::KIND_REGISTRATION_OPEN] ?? null;
                        $announcedFailed = ($announcedStatus['status'] ?? null) === CompetitionNotification::STATUS_FAILED;
                        $openFailed = ($openStatus['status'] ?? null) === CompetitionNotification::STATUS_FAILED;
                        ?>
                        <tr>
                            <td>
                                <span class="font-medium text-sand-900"><?= e($competition['name']) ?></span>
                                <!--
                                    A szezon itt is látszik, mert ez dönti el,
                                    bekerülnek-e a pontok a ranglistába. A
                                    hiánya figyelmeztetés: a felvitt pontszámok
                                    szezon nélkül egyetlen ranglistán sem
                                    jelennek meg.
                                -->
                                <?php if (!empty($competition['season_name'])): ?>
                                    <span class="block text-xs text-sand-500 mt-0.5">
                                        <?= e($competition['season_name']) ?>
                                    </span>
                                <?php else: ?>
                                    <a href="/admin/versenyek/<?= e($competition['id']) ?>/szerkeszt"
                                       class="block text-xs font-medium text-billiard-gold-700 mt-0.5 hover:underline">
                                        Nincs szezon &ndash; beállítás
                                    </a>
                                <?php endif; ?>
                            </td>
                            <td class="whitespace-nowrap">
                                <time datetime="<?= e($competition['date']) ?>">
                                    <?= date('Y. m. d.', strtotime($competition['date'])) ?>
                                </time>
                            </td>
                            <td><?= e($competition['venue']) ?></td>
                            <td class="whitespace-nowrap">
                                <?php if ($opensAt !== null): ?>
                                    <time datetime="<?= e($competition['registration_opens_at']) ?>">
                                        <?= $opensAt->format('Y. m. d. H:i') ?>
                                    </time>
                                <?php else: ?>
                                    <span class="text-sand-500">Azonnal</span>
                                <?php endif; ?>
                            </td>
                            <td class="whitespace-nowrap">
                                <time datetime="<?= e($competition['registration_deadline']) ?>">
                                    <?= date('Y. m. d. H:i', strtotime($competition['registration_deadline'])) ?>
                                </time>
                                <?php if ($notYetOpen): ?>
                                    <span class="badge badge-gold ml-1.5">Hamarosan</span>
                                <?php else: ?>
                                    <span class="badge <?= $isOpen ? 'badge-green' : 'badge-neutral' ?> ml-1.5">
                                        <?= $isOpen ? 'Nyitott' : 'Lezárult' ?>
                                    </span>
                                <?php endif; ?>
                            </td>
                            <td class="text-center">
                                <span class="badge badge-neutral tabular-nums">
                                    <?= (int)$competition['registrant_count'] ?>
                                </span>
                            </td>
                            <!--
                                Értesítések állapota és kiküldése
                                Az előjegyzett vagy kiment körlevél nem
                                küldhető újra: a gomb helyén állapotjelvény
                                jelenik meg. A sikertelen körlevél a hiba
                                okával és újraküldés gombbal látszik. A
                                kétszeres kiküldést az adatbázis is kizárja,
                                ez csak a felület oldali visszajelzés.
                            -->
                            <td>
                                <div class="flex flex-col items-start gap-1.5">
                                    <?php $renderNotificationStatus($announcedStatus, 'Kiírás'); ?>

                                    <?php if ($announcedStatus === null): ?>
                                        <?php $renderSendForm(
                                            (string) $competition['id'],
                                            CompetitionNotification::KIND_ANNOUNCED,
                                            'Kiírás küldése',
                                            'Kiküldjük a versenykiírást ' . $recipientCount . ' tagnak. Ez egyszer küldhető el. Folytatod?'
                                        ); ?>
                                    <?php elseif ($announcedFailed): ?>
                                        <?php $renderSendForm(
                                            (string) $competition['id'],
                                            CompetitionNotification::KIND_ANNOUNCED,
                                            'Kiírás újraküldése',
                                            'Újra kiküldjük a versenykiírást ' . $recipientCount . ' tagnak. Folytatod?'
                                        ); ?>
                                    <?php endif; ?>

                                    <?php $renderNotificationStatus($openStatus, 'Nevezés'); ?>

                                    <?php if ($openStatus === null && $notYetOpen): ?>
                                        <span class="badge badge-neutral" title="A nevezés megnyílásakor automatikusan kimegy">
                                            Nevezés: várakozik
                                        </span>
                                    <?php elseif ($openStatus === null && !$deadlinePassed): ?>
                                        <?php $renderSendForm(
                                            (string) $competition['id'],
                                            CompetitionNotification::KIND_REGISTRATION_OPEN,
                                            'Nevezés küldése',
                                            'Kiküldjük a nevezésindítási értesítést ' . $recipientCount . ' tagnak. Ez egyszer küldhető el. Folytatod?'
                                        ); ?>
                                    <?php elseif ($openFailed && !$notYetOpen && !$deadlinePassed): ?>
                                        <?php $renderSendForm(
                                            (string) $competition['id'],
                                            CompetitionNotification::KIND_REGISTRATION_OPEN,
                                            'Nevezés újraküldése',
                                            'Újra kiküldjük a nevezésindítási értesítést ' . $recipientCount . ' tagnak. Folytatod?'
                                        ); ?>
                                    <?php endif; ?>
                                </div>
                            </td>
                            <td>
                                <div class="flex items-center justify-end gap-2">
                                    <a href="/admin/versenyek/<?= e($competition['id']) ?>/nevezesek" class="btn btn-secondary btn-sm">
                                        Nevezők
                                    </a>
                                    <a href="/admin/versenyek/<?= e($competition['id']) ?>/szerkeszt" class="btn btn-secondary btn-sm">
                                        Szerkesztés
                                    </a>
                                    <form method="POST" action="/admin/versenyek/<?= e($competition['id']) ?>/torol"
                                          data-confirm="Biztosan törlöd a versenyt? Az összes hozzá tartozó nevezés is törlődik.">
                                        <button type="submit" class="btn btn-danger btn-sm">Törlés</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
<?php endif; ?>
