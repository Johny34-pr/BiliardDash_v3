<?php
/**
 * Hírarchívum - az összes hír kereséssel, rendezéssel és lapozással
 *
 * A főoldalon csak a legfrissebb néhány hír áll, a "Továbbiak" gomb ide
 * vezet. A kereső a címben és a hír szövegében keres; a rendezés dátum vagy
 * cím szerint választható. Mindkettő GET paraméter, így a találati lista
 * címe megosztható, és a böngésző előzményében is megmarad.
 *
 * @var array  $news          A megjelenítendő hírek (id, title, summary, published_at)
 * @var int    $total         A keresésre illeszkedő hírek száma
 * @var int    $libraryCount  Az összes hír száma, keresés nélkül
 * @var string $term          A keresőszó, vagy üres string
 * @var string $sort          A választott rendezés kulcsa
 * @var array  $sortLabels    Rendezési kulcs => felirat
 * @var string $searchQuery   A keresés és a rendezés query stringként, lapozáshoz
 * @var int    $page          Aktuális oldal
 * @var int    $totalPages    Oldalak száma
 */
?>

<header class="mb-8 reveal">
    <a href="/" class="inline-flex items-center gap-1.5 text-sm font-medium text-sand-500 hover:text-billiard-green-700 transition-colors mb-6">
        <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" d="M10.5 19.5L3 12m0 0l7.5-7.5M3 12h18"/>
        </svg>
        Vissza a főoldalra
    </a>

    <div class="flex flex-wrap items-end justify-between gap-4">
        <h1 class="text-3xl md:text-[2.5rem] font-bold tracking-tightest text-billiard-green-900 rule-gold">
            Hírek
        </h1>
        <?php if ($libraryCount > 0): ?>
            <p class="text-sm text-sand-500 pb-1"><?= $libraryCount ?> hír</p>
        <?php endif; ?>
    </div>
</header>

<?php if ($libraryCount > 0): ?>
    <form method="GET" action="/hirek" role="search"
          class="card p-5 md:p-6 mb-8 reveal reveal-1">
        <div class="flex flex-col md:flex-row md:items-end gap-3">
            <div class="flex-1 min-w-0">
                <label for="kereses" class="label">Keresés a hírekben</label>
                <input type="search" id="kereses" name="kereses" value="<?= e($term) ?>"
                       maxlength="100" placeholder="pl. Okány Kupa"
                       class="field" aria-describedby="kereses-hint">
                <p id="kereses-hint" class="field-hint">
                    A cím és a hír szövege is számít. Ékezet és kis- vagy
                    nagybetű nem számít.
                </p>
            </div>

            <div class="md:w-56 shrink-0">
                <label for="rendezes" class="label">Rendezés</label>
                <select id="rendezes" name="rendezes" class="field" aria-describedby="rendezes-hint">
                    <?php foreach ($sortLabels as $key => $label): ?>
                        <option value="<?= e($key) ?>"<?= $key === $sort ? ' selected' : '' ?>>
                            <?= e($label) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <!-- Üres tipp, hogy a mező a keresővel egy vonalba kerüljön -->
                <p id="rendezes-hint" class="field-hint">&nbsp;</p>
            </div>

            <div class="flex items-center gap-2 md:pb-6">
                <button type="submit" class="btn btn-primary">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-5.197-5.197m0 0A7.5 7.5 0 105.196 5.196a7.5 7.5 0 0010.607 10.607z"/>
                    </svg>
                    Keresés
                </button>

                <?php if ($searchQuery !== ''): ?>
                    <a href="/hirek" class="btn btn-ghost">Szűrés törlése</a>
                <?php endif; ?>
            </div>
        </div>
    </form>
<?php endif; ?>

<?php if ($term !== '' && $total > 0): ?>
    <p class="text-sm text-sand-500 mb-5" role="status">
        <?= $total ?> hír a keresésre: <strong class="text-sand-900"><?= e($term) ?></strong>
    </p>
<?php endif; ?>

<?php if ($news === []): ?>
    <?php if ($libraryCount === 0): ?>
        <div class="empty-state">
            <span class="empty-state-icon">
                <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="1.6" viewBox="0 0 24 24" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M19 20H5a2 2 0 01-2-2V6a2 2 0 012-2h10a2 2 0 012 2v1m0 0h2a2 2 0 012 2v9a2 2 0 01-2 2h-2m0-13v13M7 8h6M7 12h6M7 16h3"/>
                </svg>
            </span>
            <p class="font-semibold text-sand-900">Jelenleg nincsenek hírek</p>
            <p class="text-sm text-sand-500 mt-1 max-w-sm">
                Amint megjelenik az első bejegyzés, itt fogod látni.
            </p>
        </div>
    <?php else: ?>
        <div class="empty-state">
            <span class="empty-state-icon">
                <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="1.6" viewBox="0 0 24 24" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-5.197-5.197m0 0A7.5 7.5 0 105.196 5.196a7.5 7.5 0 0010.607 10.607z"/>
                </svg>
            </span>
            <p class="font-semibold text-sand-900">Nincs találat</p>
            <p class="text-sm text-sand-500 mt-1 max-w-sm">
                A(z) &bdquo;<?= e($term) ?>&rdquo; keresésre egyetlen hír sem
                illeszkedik. Próbáld rövidebb vagy más szóval.
            </p>
            <a href="/hirek" class="btn btn-secondary btn-sm mt-6">
                Mind a <?= $libraryCount ?> hír
            </a>
        </div>
    <?php endif; ?>

<?php else: ?>
    <div class="grid gap-5 md:grid-cols-2">
        <?php foreach ($news as $i => $item): ?>
            <article class="card card-interactive overflow-hidden reveal reveal-<?= min($i + 1, 5) ?>">
                <a href="/hirek/<?= e($item['id']) ?>" class="flex flex-col h-full p-5 md:p-6">
                    <time class="text-xs font-medium text-sand-500 mb-2.5" datetime="<?= e($item['published_at']) ?>">
                        <?= date('Y. m. d.', strtotime($item['published_at'])) ?>
                    </time>
                    <h2 class="text-lg font-semibold leading-snug text-billiard-green-900 mb-2 clamp-2">
                        <?= e($item['title']) ?>
                    </h2>
                    <?php if (!empty($item['summary'])): ?>
                        <p class="text-sm text-sand-700 leading-relaxed clamp-3">
                            <?= e(mb_substr($item['summary'], 0, 200)) ?>
                        </p>
                    <?php endif; ?>
                </a>
            </article>
        <?php endforeach; ?>
    </div>

    <!--
        Lapozás
        A keresőszó és a rendezés a hivatkozásokba is bekerül, különben a
        második lapon elveszne, és a látogató a teljes listában találná magát.
    -->
    <?php if ($totalPages > 1): ?>
        <?php
        $pageBase = '/hirek' . ($searchQuery !== '' ? $searchQuery . '&' : '?') . 'oldal=';
        ?>
        <nav class="flex items-center justify-between gap-4 mt-8" aria-label="Hírek lapozása">
            <?php if ($page > 1): ?>
                <a href="<?= e($pageBase . ($page - 1)) ?>" class="btn btn-secondary btn-sm">Előző</a>
            <?php else: ?>
                <span></span>
            <?php endif; ?>

            <span class="text-sm text-sand-500 tabular-nums"><?= $page ?> / <?= $totalPages ?></span>

            <?php if ($page < $totalPages): ?>
                <a href="<?= e($pageBase . ($page + 1)) ?>" class="btn btn-secondary btn-sm">Következő</a>
            <?php else: ?>
                <span></span>
            <?php endif; ?>
        </nav>
    <?php endif; ?>
<?php endif; ?>
