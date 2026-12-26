<?php
/**
 * Fiókom - a felhasználó által rögzített nevezések
 *
 * Tartalmazza a saját nevezéseket és azokat is, amelyeket a felhasználó
 * másnak vitt fel. A visszavonás csak a nevezési határidő lejártáig
 * lehetséges, utána a névsor véglegesnek tekintendő.
 *
 * @var array $user           A bejelentkezett felhasználó (id, name, email, phone)
 * @var array $registrations  Nevezések a verseny adataival együtt
 * @var array $passwordErrors A jelszóváltás hibái (mező => üzenet)
 * @var array $deleteErrors   A fióktörlés hibái (mező => üzenet)
 */
$now = new DateTimeImmutable();
$monthsShort = ['jan', 'feb', 'márc', 'ápr', 'máj', 'jún', 'júl', 'aug', 'szep', 'okt', 'nov', 'dec'];

// A saját nevezés az, ahol a nevező e-maile megegyezik a fiók e-mailjével
$ownEmail = mb_strtolower($user['email']);

/*
 * A fióktörlés következményeit előre meg kell tudni mondani, mert a művelet
 * visszafordíthatatlan. A szabály ugyanaz, mint a szolgáltatásban: a még
 * nyitott versenyek nevezése visszavonódik, a lezárultaké névtelenítve
 * megmarad.
 */
$upcomingCount = 0;
$pastCount = 0;

foreach ($registrations as $registration) {
    if (new DateTimeImmutable($registration['registration_deadline']) > $now) {
        $upcomingCount++;
    } else {
        $pastCount++;
    }
}
?>

<div class="max-w-4xl mx-auto reveal">

    <!-- Fiók fejléc -->
    <header class="mb-9">
        <p class="eyebrow mb-3">
            <span class="w-6 h-px bg-billiard-gold-400" aria-hidden="true"></span>
            Látogatói fiók
        </p>
        <div class="flex flex-wrap items-end justify-between gap-4">
            <div>
                <h1 class="text-3xl md:text-[2.5rem] font-bold tracking-tightest text-billiard-green-900">
                    <?= e($user['name']) ?>
                </h1>
                <p class="text-sand-500 mt-1"><?= e($user['email']) ?></p>
            </div>
            <div class="flex items-center gap-2">
                <a href="/nevezes" class="btn btn-primary btn-sm">Új nevezés</a>
                <a href="/kilepes" class="btn btn-ghost btn-sm">Kilépés a fiókból</a>
            </div>
        </div>

        <?php if (\App\Core\Session::isAdmin()): ?>
            <!-- A két szerep elhatárolása azoknak, akik egyszerre mindkettőben vannak -->
            <div class="alert alert-info mt-5">
                <svg fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M11.25 11.25l.041-.02a.75.75 0 011.063.852l-.708 2.836a.75.75 0 001.063.853l.041-.021M21 12a9 9 0 11-18 0 9 9 0 0118 0zm-9-3.75h.008v.008H12V8.25z"/>
                </svg>
                <div class="text-sm">
                    <p class="alert-title mb-0.5">Szervezői hozzáférésed is aktív</p>
                    <p>
                        Ez az oldal a saját nevezéseidet mutatja. Az összes nevezés kezeléséhez
                        a <a href="/admin/versenyek" class="font-medium underline">szervezői felület</a> kell.
                    </p>
                </div>
            </div>
        <?php endif; ?>
    </header>

    <!-- Nevezések -->
    <section aria-labelledby="my-registrations">
        <div class="flex items-end justify-between gap-4 mb-6">
            <h2 id="my-registrations" class="text-2xl font-bold tracking-tightest text-billiard-green-900 rule-gold">
                Nevezéseim
            </h2>
            <?php if (!empty($registrations)): ?>
                <p class="text-sm text-sand-500 pb-1"><?= count($registrations) ?> nevezés</p>
            <?php endif; ?>
        </div>

        <?php if (empty($registrations)): ?>
            <div class="empty-state">
                <span class="empty-state-icon">
                    <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="1.6" viewBox="0 0 24 24" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M9 12h3.75M9 15h3.75M9 18h3.75m3 .75H18a2.25 2.25 0 002.25-2.25V6.108c0-1.135-.845-2.098-1.976-2.192a48.424 48.424 0 00-1.123-.08m-5.801 0c-.065.21-.1.433-.1.664 0 .414.336.75.75.75h4.5a.75.75 0 00.75-.75 2.25 2.25 0 00-.1-.664m-5.8 0A2.251 2.251 0 0113.5 2.25H15c1.012 0 1.867.668 2.15 1.586m-5.8 0c-.376.023-.75.05-1.124.08C9.095 4.01 8.25 4.973 8.25 6.108V8.25m0 0H4.875c-.621 0-1.125.504-1.125 1.125v11.25c0 .621.504 1.125 1.125 1.125h9.75c.621 0 1.125-.504 1.125-1.125V9.375c0-.621-.504-1.125-1.125-1.125H8.25z"/>
                    </svg>
                </span>
                <p class="font-semibold text-sand-900">Még nincs nevezésed</p>
                <p class="text-sm text-sand-500 mt-1 max-w-sm">
                    Nézd meg a nyitott versenyeket, és nevezz magadnak vagy akár másnak.
                </p>
                <a href="/nevezes" class="btn btn-primary btn-sm mt-6">Nyitott versenyek</a>
            </div>

        <?php else: ?>
            <div class="space-y-4">
                <?php foreach ($registrations as $i => $reg): ?>
                    <?php
                    $date = new DateTimeImmutable($reg['competition_date']);
                    $deadline = new DateTimeImmutable($reg['registration_deadline']);
                    $canCancel = $deadline > $now;
                    $isOwn = mb_strtolower($reg['email']) === $ownEmail;
                    ?>
                    <article class="card overflow-hidden reveal reveal-<?= min($i + 1, 5) ?>">
                        <div class="flex flex-col sm:flex-row">

                            <!-- Dátum-jelvény -->
                            <div class="flex sm:flex-col items-center justify-center gap-2 sm:gap-0 shrink-0
                                        px-6 py-4 sm:py-6 sm:w-28 bg-billiard-green-900 text-white">
                                <span class="text-3xl font-bold leading-none tracking-tightest">
                                    <?= $date->format('j') ?>
                                </span>
                                <span class="text-xs font-semibold uppercase tracking-wider text-billiard-gold-300 sm:mt-1">
                                    <?= $monthsShort[(int)$date->format('n') - 1] ?>
                                </span>
                                <span class="text-xs text-white/45 sm:mt-0.5"><?= $date->format('Y') ?></span>
                            </div>

                            <!-- Adatok -->
                            <div class="flex-1 flex flex-col md:flex-row md:items-center gap-5 p-5 md:p-6">
                                <div class="flex-1 min-w-0">
                                    <div class="flex flex-wrap items-center gap-2 mb-2">
                                        <h3 class="text-lg font-semibold tracking-tightest text-billiard-green-900">
                                            <?= e($reg['competition_name']) ?>
                                        </h3>
                                        <span class="badge <?= $isOwn ? 'badge-green' : 'badge-gold' ?>">
                                            <?= $isOwn ? 'Saját nevezés' : 'Más nevében' ?>
                                        </span>
                                        <?php if (!$canCancel): ?>
                                            <span class="badge badge-neutral">Véglegesítve</span>
                                        <?php endif; ?>
                                    </div>

                                    <dl class="space-y-1 text-sm text-sand-700">
                                        <?php if (!$isOwn): ?>
                                            <div class="inline-flex gap-1.5 mr-5">
                                                <dt class="text-sand-500">Nevező:</dt>
                                                <dd class="font-medium"><?= e($reg['full_name']) ?></dd>
                                            </div>
                                            <div class="inline-flex gap-1.5">
                                                <dt class="text-sand-500">E-mail:</dt>
                                                <dd class="font-medium"><?= e($reg['email']) ?></dd>
                                            </div>
                                        <?php endif; ?>
                                        <div class="flex flex-wrap gap-x-5 gap-y-1 pt-0.5">
                                            <div class="inline-flex gap-1.5">
                                                <dt class="text-sand-500">Helyszín:</dt>
                                                <dd><?= e($reg['competition_venue']) ?></dd>
                                            </div>
                                            <div class="inline-flex gap-1.5">
                                                <dt class="text-sand-500">Határidő:</dt>
                                                <dd>
                                                    <time datetime="<?= e($reg['registration_deadline']) ?>">
                                                        <?= $deadline->format('Y. m. d. H:i') ?>
                                                    </time>
                                                </dd>
                                            </div>
                                        </div>
                                    </dl>
                                </div>

                                <!-- Visszavonás -->
                                <div class="shrink-0">
                                    <?php if ($canCancel): ?>
                                        <form method="POST"
                                              action="/fiok/nevezes/<?= e($reg['id']) ?>/visszavonas"
                                              data-confirm="Biztosan visszavonod ezt a nevezést?<?= $isOwn ? '' : ' A nevező: ' . addslashes($reg['full_name']) ?>">
                                            <button type="submit" class="btn btn-danger btn-sm w-full md:w-auto">
                                                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true">
                                                    <path stroke-linecap="round" stroke-linejoin="round" d="M14.74 9l-.346 9m-4.788 0L9.26 9m9.968-3.21c.342.052.682.107 1.022.166m-1.022-.165L18.16 19.673a2.25 2.25 0 01-2.244 2.077H8.084a2.25 2.25 0 01-2.244-2.077L4.772 5.79m14.456 0a48.108 48.108 0 00-3.478-.397m-12 .562c.34-.059.68-.114 1.022-.165m0 0a48.11 48.11 0 013.478-.397m7.5 0v-.916c0-1.18-.91-2.164-2.09-2.201a51.964 51.964 0 00-3.32 0c-1.18.037-2.09 1.022-2.09 2.201v.916m7.5 0a48.667 48.667 0 00-7.5 0"/>
                                                </svg>
                                                Visszavonás
                                            </button>
                                        </form>
                                    <?php else: ?>
                                        <p class="text-xs text-sand-500 max-w-[11rem] md:text-right">
                                            A határidő lejárt, a visszavonáshoz keresd a szervezőt.
                                        </p>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>

    <!--
        Jelszó megváltoztatása
        Natív <details>, tehát JavaScript nélkül is nyitható; hiba esetén
        nyitva marad. Akkor a legfontosabb, ha a szervező visszaállította a
        jelszót: a generált, véletlen jelszó itt cserélhető megjegyezhetőre.
    -->
    <section class="mt-12" aria-labelledby="password-heading">
        <h2 id="password-heading" class="text-xl font-semibold tracking-tightest text-billiard-green-900 mb-4">
            Jelszó
        </h2>

        <div class="card p-6">
            <details <?= ($passwordErrors !== [] ? 'open' : '') ?>>
                <summary class="btn btn-secondary btn-sm w-fit">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 5.25a3 3 0 013 3m3 0a6 6 0 01-7.029 5.912c-.563-.097-1.159.026-1.563.43L10.5 17.25H8.25v2.25H6v2.25H2.25v-2.818c0-.597.237-1.17.659-1.591l6.499-6.499c.404-.404.527-1 .43-1.563A6 6 0 1121.75 8.25z"/>
                    </svg>
                    Jelszó megváltoztatása
                </summary>

                <form method="POST" action="/fiok/jelszo" class="mt-5 space-y-4 max-w-md" novalidate>
                    <div>
                        <label for="current_password" class="label">Jelenlegi jelszó</label>
                        <input type="password" id="current_password" name="current_password"
                               required autocomplete="current-password"
                               class="field<?= isset($passwordErrors['currentPassword']) ? ' field-error' : '' ?>"
                               <?= isset($passwordErrors['currentPassword'])
                                    ? 'aria-describedby="current_password-error" aria-invalid="true"'
                                    : '' ?>>
                        <?php if (isset($passwordErrors['currentPassword'])): ?>
                            <p id="current_password-error" class="field-message" role="alert">
                                <?= e($passwordErrors['currentPassword']) ?>
                            </p>
                        <?php endif; ?>
                        <p class="field-hint">
                            Nem emlékszel rá?
                            <a href="/elfelejtett-jelszo" class="font-medium text-billiard-green-600 hover:underline">Kérj új jelszót e-mailben</a>.
                        </p>
                    </div>

                    <div>
                        <label for="new_password" class="label">Új jelszó</label>
                        <input type="password" id="new_password" name="new_password"
                               required autocomplete="new-password"
                               minlength="<?= \App\Services\AuthService::MIN_PASSWORD_LENGTH ?>"
                               class="field<?= isset($passwordErrors['newPassword']) ? ' field-error' : '' ?>"
                               <?= isset($passwordErrors['newPassword'])
                                    ? 'aria-describedby="new_password-error" aria-invalid="true"'
                                    : 'aria-describedby="new_password-hint"' ?>>
                        <?php if (isset($passwordErrors['newPassword'])): ?>
                            <p id="new_password-error" class="field-message" role="alert">
                                <?= e($passwordErrors['newPassword']) ?>
                            </p>
                        <?php else: ?>
                            <p id="new_password-hint" class="field-hint">
                                Legalább <?= \App\Services\AuthService::MIN_PASSWORD_LENGTH ?> karakter.
                            </p>
                        <?php endif; ?>
                    </div>

                    <div>
                        <label for="new_password_confirm" class="label">Új jelszó megerősítése</label>
                        <input type="password" id="new_password_confirm" name="new_password_confirm"
                               required autocomplete="new-password"
                               class="field<?= isset($passwordErrors['newPasswordConfirm']) ? ' field-error' : '' ?>"
                               <?= isset($passwordErrors['newPasswordConfirm'])
                                    ? 'aria-describedby="new_password_confirm-error" aria-invalid="true"'
                                    : '' ?>>
                        <?php if (isset($passwordErrors['newPasswordConfirm'])): ?>
                            <p id="new_password_confirm-error" class="field-message" role="alert">
                                <?= e($passwordErrors['newPasswordConfirm']) ?>
                            </p>
                        <?php endif; ?>
                    </div>

                    <div class="pt-1">
                        <button type="submit" class="btn btn-primary">Jelszó mentése</button>
                    </div>

                    <p class="field-hint">
                        A jelszóváltás után a többi eszközödön ki kell lépned és
                        újra belépned.
                    </p>
                </form>
            </details>
        </div>
    </section>

    <!--
        Fiók törlése
        Visszafordíthatatlan, ezért (1) össze van csukva, (2) előre
        felsoroljuk, mi történik, (3) a jelszó megadása kötelező. A
        data-confirm csak kényelmi réteg: a kiszolgáló a jelszót akkor is
        megkívánja, ha a JavaScript nem fut.
    -->
    <section class="mt-12" aria-labelledby="delete-account-heading">
        <h2 id="delete-account-heading" class="text-xl font-semibold tracking-tightest text-billiard-green-900 mb-4">
            Fiók törlése
        </h2>

        <div class="card p-6 border-red-500">
            <details <?= ($deleteErrors !== [] ? 'open' : '') ?>>
                <summary class="btn btn-secondary btn-sm w-fit">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M14.74 9l-.346 9m-4.788 0L9.26 9m9.968-3.21c.342.052.682.107 1.022.166m-1.022-.165L18.16 19.673a2.25 2.25 0 01-2.244 2.077H8.084a2.25 2.25 0 01-2.244-2.077L4.772 5.79m14.456 0a48.108 48.108 0 00-3.478-.397m-12 .562c.34-.059.68-.114 1.022-.165m0 0a48.11 48.11 0 013.478-.397m7.5 0v-.916c0-1.18-.91-2.164-2.09-2.201a51.964 51.964 0 00-3.32 0c-1.18.037-2.09 1.022-2.09 2.201v.916m7.5 0a48.667 48.667 0 00-7.5 0"/>
                    </svg>
                    Szeretném törölni a fiókomat
                </summary>

                <div class="mt-5 max-w-md">
                    <p class="text-sm text-sand-700 mb-4">
                        A törlés <strong>nem vonható vissza</strong>. Ez történik:
                    </p>

                    <ul class="space-y-2.5 text-sm text-sand-700 mb-5">
                        <li class="flex gap-2.5">
                            <span class="text-red-600 mt-0.5" aria-hidden="true">&bull;</span>
                            <span>
                                A fiókod megszűnik, és ezzel a belépés is. Új nevezéshez
                                új fiókot kell létrehoznod.
                            </span>
                        </li>

                        <?php if ($upcomingCount > 0): ?>
                            <li class="flex gap-2.5">
                                <span class="text-red-600 mt-0.5" aria-hidden="true">&bull;</span>
                                <span>
                                    <strong><?= $upcomingCount ?></strong> még nyitott versenyre
                                    beadott nevezésedet <strong>visszavonjuk</strong> &ndash; nem
                                    fogsz szerepelni a névsorban.
                                </span>
                            </li>
                        <?php endif; ?>

                        <?php if ($pastCount > 0): ?>
                            <li class="flex gap-2.5">
                                <span class="text-sand-400 mt-0.5" aria-hidden="true">&bull;</span>
                                <span>
                                    <strong><?= $pastCount ?></strong> lezárult verseny névsorában
                                    a <strong>neved megmarad</strong>, mert az a klub
                                    versenytörténetének része. Az e-mail címedet és a
                                    telefonszámodat viszont eltávolítjuk.
                                </span>
                            </li>
                        <?php endif; ?>

                        <li class="flex gap-2.5">
                            <span class="text-sand-400 mt-0.5" aria-hidden="true">&bull;</span>
                            <span>
                                A ranglistán szerzett pontjaid a nevednél megmaradnak: a
                                szezon állása nem változik meg visszamenőleg.
                            </span>
                        </li>
                    </ul>

                    <p class="text-sm text-sand-600 mb-5">
                        Ha csak a leveleket nem szeretnéd, vagy egy adat hibás, keresd
                        inkább a szervezőt &ndash; a fiókot nem kell megszüntetni hozzá.
                    </p>

                    <form method="POST" action="/fiok/torles" class="space-y-4" novalidate
                          data-confirm="Biztosan törlöd a fiókodat? Ez nem vonható vissza.">
                        <div>
                            <label for="delete_password" class="label">
                                A jelszavad a megerősítéshez
                            </label>
                            <input type="password" id="delete_password" name="password"
                                   required autocomplete="current-password"
                                   class="field<?= isset($deleteErrors['password']) ? ' field-error' : '' ?>"
                                   <?= isset($deleteErrors['password'])
                                        ? 'aria-describedby="delete_password-error" aria-invalid="true"'
                                        : 'aria-describedby="delete_password-hint"' ?>>
                            <?php if (isset($deleteErrors['password'])): ?>
                                <p id="delete_password-error" class="field-message" role="alert">
                                    <?= e($deleteErrors['password']) ?>
                                </p>
                            <?php else: ?>
                                <p id="delete_password-hint" class="field-hint">
                                    Azért kérjük, hogy más ne tudja törölni a fiókodat.
                                </p>
                            <?php endif; ?>
                        </div>

                        <div class="pt-1">
                            <button type="submit" class="btn btn-danger">
                                Fiók végleges törlése
                            </button>
                        </div>
                    </form>
                </div>
            </details>
        </div>
    </section>
</div>
