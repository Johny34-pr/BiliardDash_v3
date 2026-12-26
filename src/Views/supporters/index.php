<?php
/**
 * Támogatók nyilvános oldala
 *
 * Közös kártyalistában jeleníti meg a cégeket és a magánszemélyeket,
 * támogatási fokozat szerint rendezve (Főtámogató → Kiemelt támogató → Támogató),
 * típus-jelvénnyel (Cég / Magánszemély) megkülönböztetve.
 *
 * @var array  $supporters       A megjelenítendő támogatók listája
 * @var array  $summary          Darabszámok: total, companies, individuals
 * @var string $activeFilterSlug Aktív szűrő ('', 'ceg', 'maganszemely')
 */

use App\Services\SupporterService;

$totalCount = (int) ($summary['total'] ?? 0);
$companyCount = (int) ($summary['companies'] ?? 0);
$individualCount = (int) ($summary['individuals'] ?? 0);

$showFilterBar = ($companyCount > 0 && $individualCount > 0) || $activeFilterSlug !== '';

$filterBase = 'inline-flex items-center gap-2 px-4 py-2 rounded-xl text-sm font-semibold transition-colors border ';
$filterActive = 'bg-billiard-green-900 text-white border-billiard-green-900';
$filterInactive = 'bg-white text-sand-700 border-sand-200 hover:border-billiard-green-300 hover:text-billiard-green-800';

$allTabClass = $filterBase . ($activeFilterSlug === '' ? $filterActive : $filterInactive);
$companyTabClass = $filterBase . ($activeFilterSlug === 'ceg' ? $filterActive : $filterInactive);
$individualTabClass = $filterBase . ($activeFilterSlug === 'maganszemely' ? $filterActive : $filterInactive);
?>

<header class="mb-8 reveal">
    <p class="eyebrow mb-3">
        <span class="w-6 h-px bg-billiard-gold-400" aria-hidden="true"></span>
        Közösség
    </p>
    <div class="flex flex-wrap items-end justify-between gap-4">
        <h1 class="text-3xl md:text-[2.5rem] font-bold tracking-tightest text-billiard-green-900 rule-gold">
            Támogatók
        </h1>
        <?php if ($totalCount > 0): ?>
            <p class="text-sm text-sand-500 pb-1">
                <?= $totalCount ?> támogató
                <?php if ($companyCount > 0): ?>
                    &middot; <?= $companyCount ?> cég
                <?php endif; ?>
                <?php if ($individualCount > 0): ?>
                    &middot; <?= $individualCount ?> magánszemély
                <?php endif; ?>
            </p>
        <?php endif; ?>
    </div>

    <p class="text-sand-600 mt-4 max-w-reading leading-relaxed">
        Köszönjük mindazoknak a vállalkozásoknak, szervezeteknek és
        magánszemélyeknek, akik támogatásukkal hozzájárulnak az Okányi Biliárd
        Klub működéséhez és versenyeink sikeres megrendezéséhez.
    </p>
</header>

<?php if ($showFilterBar): ?>
    <nav class="flex flex-wrap items-center gap-2 mb-8 reveal reveal-1" aria-label="Támogatók szűrése típus szerint">
        <a href="/tamogatok"
           class="<?= $allTabClass ?>"
           <?= $activeFilterSlug === '' ? 'aria-current="page"' : '' ?>>
            Mind
            <span class="text-xs opacity-75">(<?= $totalCount ?>)</span>
        </a>
        <a href="/tamogatok?tipus=ceg"
           class="<?= $companyTabClass ?>"
           <?= $activeFilterSlug === 'ceg' ? 'aria-current="page"' : '' ?>>
            <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="M3.75 21h16.5M4.5 3h15M5.25 3v18m13.5-18v18M9 6.75h1.5m-1.5 3h1.5m-1.5 3h1.5m3-6H15m-1.5 3H15m-1.5 3H15M9 21v-3.375c0-.621.504-1.125 1.125-1.125h3.75c.621 0 1.125.504 1.125 1.125V21"/>
            </svg>
            Cégek
            <span class="text-xs opacity-75">(<?= $companyCount ?>)</span>
        </a>
        <a href="/tamogatok?tipus=maganszemely"
           class="<?= $individualTabClass ?>"
           <?= $activeFilterSlug === 'maganszemely' ? 'aria-current="page"' : '' ?>>
            <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 6a3.75 3.75 0 11-7.5 0 3.75 3.75 0 017.5 0zM4.501 20.118a7.5 7.5 0 0114.998 0A17.933 17.933 0 0112 21.75c-2.676 0-5.216-.584-7.499-1.632z"/>
            </svg>
            Magánszemélyek
            <span class="text-xs opacity-75">(<?= $individualCount ?>)</span>
        </a>
    </nav>
<?php endif; ?>

<?php if ($supporters === []): ?>
    <?php if ($totalCount === 0): ?>
        <div class="empty-state">
            <span class="empty-state-icon">
                <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="1.6" viewBox="0 0 24 24" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M21 8.25c0-2.485-2.099-4.5-4.688-4.5-1.935 0-3.597 1.126-4.312 2.733-.715-1.607-2.377-2.733-4.313-2.733C5.1 3.75 3 5.765 3 8.25c0 7.22 9 12 9 12s9-4.78 9-12z"/>
                </svg>
            </span>
            <p class="font-semibold text-sand-900">Még nincsenek feltöltve támogatók</p>
            <p class="text-sm text-sand-500 mt-1 max-w-sm">
                A klubot támogató cégek és magánszemélyek hamarosan itt jelennek meg.
            </p>
            <a href="/tarshonlapok" class="btn btn-secondary btn-sm mt-6">Kapcsolatfelvétel</a>
        </div>
    <?php else: ?>
        <div class="empty-state">
            <span class="empty-state-icon">
                <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="1.6" viewBox="0 0 24 24" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m9-.75a9 9 0 11-18 0 9 9 0 0118 0zm-9 3.75h.008v.008H12v-.008z"/>
                </svg>
            </span>
            <p class="font-semibold text-sand-900">Ebben a kategóriában még nincs támogató</p>
            <a href="/tamogatok" class="btn btn-secondary btn-sm mt-5">Összes támogató megtekintése</a>
        </div>
    <?php endif; ?>

<?php else: ?>
    <div class="grid gap-5 md:grid-cols-2">
        <?php foreach ($supporters as $i => $supporter): ?>
            <?php
            $type = (string) ($supporter['supporter_type'] ?? SupporterService::TYPE_COMPANY);
            $isCompany = $type === SupporterService::TYPE_COMPANY;
            $typeLabel = SupporterService::TYPES[$type] ?? 'Támogató';

            $tier = (string) ($supporter['tier'] ?? SupporterService::TIER_SUPPORTER);
            $tierLabel = SupporterService::TIERS[$tier] ?? 'Támogató';
            $isMain = $tier === SupporterService::TIER_MAIN;
            $isFeatured = $tier === SupporterService::TIER_FEATURED;

            $logoPath = trim((string) ($supporter['logo_path'] ?? ''));
            $websiteUrl = trim((string) ($supporter['website_url'] ?? ''));
            $description = trim((string) ($supporter['description'] ?? ''));

            // Osztálynevek előre összeállítva a stíluslap-generátor szabályai szerint
            $cardClass = 'card p-6 flex flex-col justify-between overflow-hidden reveal reveal-'
                . min($i + 1, 5)
                . ($isMain ? ' border-billiard-gold-300' : '');

            $tierBadgeClass = match ($tier) {
                SupporterService::TIER_MAIN => 'badge badge-gold',
                SupporterService::TIER_FEATURED => 'badge badge-green',
                default => 'badge badge-neutral',
            };

            $typeBadgeClass = $isCompany
                ? 'inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-xs font-semibold bg-billiard-green-900 text-white'
                : 'inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-xs font-semibold bg-sand-200 text-sand-800';

            $avatarBoxClass = $isCompany
                ? 'grid place-items-center w-16 h-16 shrink-0 rounded-xl bg-billiard-green-50 text-billiard-green-700 border border-billiard-green-100'
                : 'grid place-items-center w-16 h-16 shrink-0 rounded-xl bg-sand-100 text-sand-700 border border-sand-200';
            ?>
            <article class="<?= $cardClass ?>">
                <?php if ($isMain): ?>
                    <div class="h-1 -mx-6 -mt-6 mb-5 bg-gradient-to-r from-billiard-gold-400 via-billiard-gold-300 to-billiard-gold-400" aria-hidden="true"></div>
                <?php endif; ?>

                <div>
                    <div class="flex items-start gap-4">
                        <!-- Logó vagy típus-ikon -->
                        <?php if ($isCompany && $logoPath !== ''): ?>
                            <div class="grid place-items-center w-16 h-16 shrink-0 rounded-xl bg-white border border-sand-200 p-1.5 overflow-hidden">
                                <img src="<?= e(publicAsset($logoPath)) ?>"
                                     alt="<?= e($supporter['name']) ?> logó"
                                     loading="lazy"
                                     class="max-w-full max-h-full object-contain">
                            </div>
                        <?php else: ?>
                            <div class="<?= $avatarBoxClass ?>" aria-hidden="true">
                                <?php if ($isCompany): ?>
                                    <svg class="w-7 h-7" fill="none" stroke="currentColor" stroke-width="1.6" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M3.75 21h16.5M4.5 3h15M5.25 3v18m13.5-18v18M9 6.75h1.5m-1.5 3h1.5m-1.5 3h1.5m3-6H15m-1.5 3H15m-1.5 3H15M9 21v-3.375c0-.621.504-1.125 1.125-1.125h3.75c.621 0 1.125.504 1.125 1.125V21"/>
                                    </svg>
                                <?php else: ?>
                                    <svg class="w-7 h-7" fill="none" stroke="currentColor" stroke-width="1.6" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 6a3.75 3.75 0 11-7.5 0 3.75 3.75 0 017.5 0zM4.501 20.118a7.5 7.5 0 0114.998 0A17.933 17.933 0 0112 21.75c-2.676 0-5.216-.584-7.499-1.632z"/>
                                    </svg>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>

                        <div class="min-w-0 flex-1">
                            <!-- Típus és támogatási fokozat jelvények -->
                            <div class="flex flex-wrap items-center gap-1.5 mb-2">
                                <span class="<?= $typeBadgeClass ?>">
                                    <?php if ($isCompany): ?>
                                        <svg class="w-3.5 h-3.5 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                                            <path stroke-linecap="round" stroke-linejoin="round" d="M3.75 21h16.5M4.5 3h15M5.25 3v18m13.5-18v18M9 6.75h1.5m-1.5 3h1.5m-1.5 3h1.5m3-6H15m-1.5 3H15m-1.5 3H15M9 21v-3.375c0-.621.504-1.125 1.125-1.125h3.75c.621 0 1.125.504 1.125 1.125V21"/>
                                        </svg>
                                    <?php else: ?>
                                        <svg class="w-3.5 h-3.5 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                                            <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 6a3.75 3.75 0 11-7.5 0 3.75 3.75 0 017.5 0zM4.501 20.118a7.5 7.5 0 0114.998 0A17.933 17.933 0 0112 21.75c-2.676 0-5.216-.584-7.499-1.632z"/>
                                        </svg>
                                    <?php endif; ?>
                                    <?= e($typeLabel) ?>
                                </span>

                                <span class="<?= $tierBadgeClass ?>">
                                    <?php if ($isMain): ?>
                                        <svg class="w-3.5 h-3.5 shrink-0" fill="currentColor" viewBox="0 0 20 20" aria-hidden="true">
                                            <path d="M9.049 2.927c.3-.921 1.603-.921 1.902 0l1.07 3.292a1 1 0 00.95.69h3.462c.969 0 1.371 1.24.588 1.81l-2.8 2.034a1 1 0 00-.364 1.118l1.07 3.292c.3.921-.755 1.688-1.54 1.118l-2.8-2.034a1 1 0 00-1.175 0l-2.8 2.034c-.784.57-1.838-.197-1.539-1.118l1.07-3.292a1 1 0 00-.364-1.118L2.98 8.72c-.783-.57-.38-1.81.588-1.81h3.461a1 1 0 00.951-.69l1.07-3.292z"/>
                                        </svg>
                                    <?php endif; ?>
                                    <?= e($tierLabel) ?>
                                </span>
                            </div>

                            <h2 class="text-lg md:text-xl font-semibold tracking-tightest text-billiard-green-900 break-words">
                                <?= e($supporter['name']) ?>
                            </h2>
                        </div>
                    </div>

                    <?php if ($description !== ''): ?>
                        <p class="text-sm text-sand-600 leading-relaxed mt-4 whitespace-pre-line"><?= e($description) ?></p>
                    <?php endif; ?>
                </div>

                <?php if ($isCompany && $websiteUrl !== ''): ?>
                    <div class="mt-5 pt-4 border-t border-sand-200">
                        <a href="<?= e($websiteUrl) ?>" target="_blank" rel="noopener noreferrer"
                           class="inline-flex items-center gap-1.5 text-sm font-semibold text-billiard-green-700 hover:underline break-all">
                            <?= e((string) preg_replace('#^https?://(www\.)?#i', '', rtrim($websiteUrl, '/'))) ?>
                            <svg class="w-3.5 h-3.5 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M13.5 6H5.25A2.25 2.25 0 003 8.25v10.5A2.25 2.25 0 005.25 21h10.5A2.25 2.25 0 0018 18.75V10.5m-10.5 6L21 3m0 0h-5.25M21 3v5.25"/>
                            </svg>
                            <span class="sr-only">(új lapon nyílik)</span>
                        </a>
                    </div>
                <?php endif; ?>
            </article>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<!-- Kapcsolatfelvételi sáv potenciális támogatóknak -->
<section class="card p-6 md:p-7 mt-12 bg-sand-50 border-sand-200 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
    <div>
        <h2 class="text-lg font-semibold text-billiard-green-900">Szeretnéd támogatni a klubot?</h2>
        <p class="text-sm text-sand-600 mt-1">
            Cégként vagy magánszemélyként is örömmel fogadjuk a megkeresésedet a klub elérhetőségein.
        </p>
    </div>
    <a href="/tarshonlapok" class="btn btn-secondary btn-sm shrink-0">Elérhetőségeink</a>
</section>
