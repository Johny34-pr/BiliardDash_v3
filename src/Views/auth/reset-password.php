<?php
/**
 * Új jelszó megadása a levélben kapott hivatkozással
 *
 * Ha a hivatkozás érvénytelen, lejárt vagy már felhasználták, az űrlap
 * helyett egy egykattintásos "új hivatkozás kérése" lehetőség jelenik meg.
 *
 * @var array $errors Validációs hibák
 * @var array $data   user: a tokenhez tartozó fiók, vagy null
 */

use App\Services\AuthService;

$user = $data['user'] ?? null;
$minPassword = AuthService::MIN_PASSWORD_LENGTH;
?>
<div class="max-w-md mx-auto reveal">

    <header class="mb-7 text-center">
        <p class="eyebrow justify-center mb-3">
            <span class="w-6 h-px bg-billiard-gold-400" aria-hidden="true"></span>
            Látogatói fiók
        </p>
        <h1 class="text-3xl font-bold tracking-tightest text-billiard-green-900">
            <?= $user !== null ? 'Új jelszó megadása' : 'A hivatkozás már nem érvényes' ?>
        </h1>
    </header>

    <?php if ($user === null): ?>

        <div class="alert alert-warning mb-6" role="alert">
            <svg fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m9-.75a9 9 0 11-18 0 9 9 0 0118 0zm-9 3.75h.008v.008H12v-.008z"/>
            </svg>
            <span>
                A hivatkozás lejárt, vagy már felhasználták. Biztonsági okból
                minden hivatkozás csak egyszer és korlátozott ideig működik.
            </span>
        </div>

        <a href="/elfelejtett-jelszo" class="btn btn-primary w-full">Új hivatkozás kérése</a>

    <?php else: ?>

        <?php if (!empty($errors['general'])): ?>
            <div class="alert alert-error mb-6" role="alert">
                <svg fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m9-.75a9 9 0 11-18 0 9 9 0 0118 0zm-9 3.75h.008v.008H12v-.008z"/>
                </svg>
                <span><?= e($errors['general']) ?></span>
            </div>
        <?php endif; ?>

        <form method="POST" action="/jelszo-visszaallitas" class="card p-6 md:p-8 space-y-5" novalidate>

            <!--
                A fiók e-mail címe a jelszókezelőknek: ebből tudják, melyik
                bejegyzéshez mentsék az új jelszót. Csak olvasható, a
                kiszolgáló nem is használja.
            -->
            <div>
                <label for="username" class="label">Fiók</label>
                <input type="email" id="username" name="username"
                       value="<?= e($user['email']) ?>"
                       autocomplete="username" readonly
                       class="field bg-sand-50 text-sand-500">
            </div>

            <div>
                <label for="password" class="label">Új jelszó</label>
                <input type="password" id="password" name="password"
                       required autocomplete="new-password" autofocus
                       minlength="<?= $minPassword ?>"
                       class="field<?= isset($errors['password']) ? ' field-error' : '' ?>"
                       <?= isset($errors['password']) ? 'aria-describedby="password-error" aria-invalid="true"' : 'aria-describedby="password-hint"' ?>>
                <?php if (isset($errors['password'])): ?>
                    <p id="password-error" class="field-message" role="alert"><?= e($errors['password']) ?></p>
                <?php else: ?>
                    <p id="password-hint" class="field-hint">Legalább <?= $minPassword ?> karakter.</p>
                <?php endif; ?>
            </div>

            <div>
                <label for="password_confirm" class="label">Új jelszó még egyszer</label>
                <input type="password" id="password_confirm" name="password_confirm"
                       required autocomplete="new-password"
                       class="field<?= isset($errors['passwordConfirm']) ? ' field-error' : '' ?>"
                       <?= isset($errors['passwordConfirm']) ? 'aria-describedby="password-confirm-error" aria-invalid="true"' : '' ?>>
                <?php if (isset($errors['passwordConfirm'])): ?>
                    <p id="password-confirm-error" class="field-message" role="alert"><?= e($errors['passwordConfirm']) ?></p>
                <?php endif; ?>
            </div>

            <button type="submit" class="btn btn-primary w-full">Új jelszó mentése és belépés</button>

            <p class="field-hint">
                A mentés után be is léptetünk. A többi eszközödön az új jelszóval
                kell majd belépned.
            </p>
        </form>

    <?php endif; ?>

    <p class="text-center text-sm text-sand-500 mt-6">
        <a href="/belepes" class="font-semibold text-billiard-green-600 hover:underline">Vissza a belépéshez</a>
    </p>
</div>
