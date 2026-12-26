<?php
/**
 * Elfelejtett jelszó - visszaállító hivatkozás kérése e-mailben
 *
 * Két állapota van:
 *   - űrlap: az e-mail cím bekérése
 *   - elküldve: "nézd meg a postafiókod" visszajelzés újraküldéssel
 *
 * Az elküldve állapot szövege szándékosan feltételes ("ha tartozik fiók a
 * címhez"): a válasz nem árulja el, létezik-e fiók.
 *
 * @var array $errors Validációs és küldési hibák
 * @var array $data   email: a megadott cím; sent: elküldve állapot
 */

use App\Services\PasswordResetService;

$sent = !empty($data['sent']);
$email = (string) ($data['email'] ?? '');
$lifetime = PasswordResetService::TOKEN_LIFETIME_MINUTES;
$throttleMinutes = (int) ceil(PasswordResetService::RESEND_THROTTLE_SECONDS / 60);
?>
<div class="max-w-md mx-auto reveal">

    <header class="mb-7 text-center">
        <p class="eyebrow justify-center mb-3">
            <span class="w-6 h-px bg-billiard-gold-400" aria-hidden="true"></span>
            Látogatói fiók
        </p>
        <h1 class="text-3xl font-bold tracking-tightest text-billiard-green-900">
            <?= $sent ? 'Nézd meg a postafiókodat' : 'Elfelejtett jelszó' ?>
        </h1>
        <?php if (!$sent): ?>
            <p class="text-sand-500 mt-2">
                Add meg a fiókodhoz tartozó e-mail címet, és küldünk egy hivatkozást,
                amellyel új jelszót állíthatsz be.
            </p>
        <?php endif; ?>
    </header>

    <?php if (!empty($errors['general'])): ?>
        <div class="alert alert-error mb-6" role="alert">
            <svg fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m9-.75a9 9 0 11-18 0 9 9 0 0118 0zm-9 3.75h.008v.008H12v-.008z"/>
            </svg>
            <span><?= e($errors['general']) ?></span>
        </div>
    <?php endif; ?>

    <?php if ($sent): ?>

        <div class="alert alert-success mb-6" role="status">
            <svg fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="M21.75 6.75v10.5a2.25 2.25 0 01-2.25 2.25h-15a2.25 2.25 0 01-2.25-2.25V6.75m19.5 0A2.25 2.25 0 0019.5 4.5h-15a2.25 2.25 0 00-2.25 2.25m19.5 0v.243a2.25 2.25 0 01-1.07 1.916l-7.5 4.615a2.25 2.25 0 01-2.36 0L3.32 8.91a2.25 2.25 0 01-1.07-1.916V6.75"/>
            </svg>
            <div>
                <p>
                    Ha a(z) <strong><?= e($email) ?></strong> címhez tartozik fiók,
                    elküldtük rá a hivatkozást. Kattints a levélben lévő
                    <strong>„Új jelszó megadása”</strong> gombra.
                </p>
                <p class="text-sm mt-1">A hivatkozás <?= $lifetime ?> percig érvényes.</p>
            </div>
        </div>

        <div class="card p-6 md:p-8 space-y-4">
            <h2 class="font-semibold text-sand-900">Nem érkezett meg a levél?</h2>
            <ul class="space-y-2.5 text-sm text-sand-700">
                <li>Várj egy-két percet, és nézd meg a <strong>Spam</strong> vagy a <strong>Promóciók</strong> mappát is.</li>
                <li>Ellenőrizd, hogy azzal a címmel próbálkozol-e, amellyel regisztráltál.</li>
                <li>Újraküldést <?= $throttleMinutes ?> perc elteltével kérhetsz.</li>
            </ul>

            <form method="POST" action="/elfelejtett-jelszo" class="flex flex-wrap gap-3 pt-2">
                <input type="hidden" name="email" value="<?= e($email) ?>">
                <button type="submit" class="btn btn-secondary btn-sm">Levél újraküldése</button>
                <a href="/elfelejtett-jelszo" class="btn btn-ghost btn-sm">Másik címet adok meg</a>
            </form>
        </div>

    <?php else: ?>

        <form method="POST" action="/elfelejtett-jelszo" class="card p-6 md:p-8 space-y-5" novalidate>
            <div>
                <label for="email" class="label">E-mail cím</label>
                <input type="email" id="email" name="email"
                       value="<?= e($email) ?>"
                       required autocomplete="email" autofocus maxlength="255"
                       placeholder="pl. nev@example.hu"
                       class="field<?= isset($errors['email']) ? ' field-error' : '' ?>"
                       <?= isset($errors['email']) ? 'aria-describedby="email-error" aria-invalid="true"' : '' ?>>
                <?php if (isset($errors['email'])): ?>
                    <p id="email-error" class="field-message" role="alert"><?= e($errors['email']) ?></p>
                <?php endif; ?>
            </div>

            <button type="submit" class="btn btn-primary w-full">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M6 12L3.269 3.126A59.768 59.768 0 0121.485 12 59.77 59.77 0 013.27 20.876L5.999 12zm0 0h7.5"/>
                </svg>
                Hivatkozás küldése
            </button>
        </form>

        <!-- Ha a címet sem éri el, a szervezői visszaállítás marad -->
        <div class="alert alert-info mt-6">
            <svg fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="M11.25 11.25l.041-.02a.75.75 0 011.063.852l-.708 2.836a.75.75 0 001.063.853l.041-.021M21 12a9 9 0 11-18 0 9 9 0 0118 0zm-9-3.75h.008v.008H12V8.25z"/>
            </svg>
            <p class="text-sm">
                Már nem éred el ezt az e-mail címet? Írj a szervezőnek az
                <a href="mailto:info@okanyibiliard.hu" class="font-semibold hover:underline">info@okanyibiliard.hu</a>
                címre, és ő beállít neked új jelszót.
            </p>
        </div>

    <?php endif; ?>

    <p class="text-center text-sm text-sand-500 mt-6">
        Eszedbe jutott?
        <a href="/belepes" class="font-semibold text-billiard-green-600 hover:underline">Vissza a belépéshez</a>
    </p>
</div>
