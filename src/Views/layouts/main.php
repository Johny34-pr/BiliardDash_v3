<?php
/**
 * Fő layout - Okányi Biliárd Klub weboldal
 *
 * A navigáció a fejléc partial része, ezért itt már nem kerül külön betöltésre.
 *
 * @var string      $pageTitle Oldal címe
 * @var string      $content   Oldal tartalma (kontrollerben pufferelve)
 * @var string|null $metaDescription Opcionális oldalleírás
 */
?>
<!DOCTYPE html>
<html lang="hu">
<head>
    <?php require __DIR__ . '/../partials/head.php'; ?>
</head>
<body class="min-h-screen flex flex-col bg-sand-50 text-sand-900 font-sans antialiased">

    <a href="#main-content" class="skip-link">Ugrás a tartalomra</a>

    <?php
    // Szervezői mód jelzése a publikus oldalon, hogy a két szerep ne
    // keveredjen össze, és ne maradjon észrevétlenül aktív a hozzáférés.
    if (\App\Core\Session::isAdmin()) {
        require __DIR__ . '/../partials/admin-mode-bar.php';
    }
    ?>

    <?php require __DIR__ . '/../partials/header.php'; ?>

    <main id="main-content" class="flex-1 container mx-auto px-4 py-10 md:py-14">
        <?php if ($flash = \App\Core\Session::getFlash('success')): ?>
            <div class="alert alert-success flash-message mb-8" role="status">
                <svg fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75L11.25 15 15 9.75M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
                </svg>
                <span><?= e($flash) ?></span>
            </div>
        <?php endif; ?>

        <?php if ($flashError = \App\Core\Session::getFlash('error')): ?>
            <div class="alert alert-error flash-message mb-8" role="alert">
                <svg fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m9-.75a9 9 0 11-18 0 9 9 0 0118 0zm-9 3.75h.008v.008H12v-.008z"/>
                </svg>
                <span><?= e($flashError) ?></span>
            </div>
        <?php endif; ?>

        <?= $content ?? '' ?>
    </main>

    <?php require __DIR__ . '/../partials/footer.php'; ?>

    <?php if (snowEnabled()): ?>
        <canvas id="snow-canvas" class="snow-overlay no-print" aria-hidden="true" data-snow></canvas>
    <?php endif; ?>

    <!-- defer: a szkript nem tartja fel a megjelenítést, a DOM elkészülte után fut -->
    <script src="<?= e(asset('js/app.js')) ?>" defer></script>
</body>
</html>
