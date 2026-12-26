<?php
/**
 * Admin támogatók kezelése (cégek és magánszemélyek)
 *
 * Egy oldalon a lista, az új támogató felvitele és a meglévők szerkesztése.
 *
 * @var array       $supporters Támogatók listája fokozat és sorrend szerint
 * @var array       $summary    Összesítés: total, companies, individuals
 * @var array       $errors     Hibák ('new' az új űrlaphoz, vagy a támogató id-ja)
 * @var array       $data       Visszatöltött űrlapadatok hiba után
 * @var string|null $editId     Melyik támogató szerkesztő űrlapja legyen nyitva
 */

use App\Services\SupporterService;

$newType = (string) ($data['type'] ?? SupporterService::TYPE_COMPANY);
$newTier = (string) ($data['tier'] ?? SupporterService::TIER_SUPPORTER);
$newCompanyFieldsClass = 'space-y-4 p-4 rounded-xl bg-sand-50 border border-sand-200 js-company-fields'
    . ($newType === SupporterService::TYPE_INDIVIDUAL ? ' hidden' : '');
$newNameFieldClass = 'field' . (isset($errors['new']) ? ' field-error' : '');
?>

<header class="mb-7">
    <p class="eyebrow mb-2">Közösség</p>
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <h1 class="text-2xl md:text-3xl font-bold tracking-tightest text-billiard-green-900">Támogatók</h1>
            <p class="text-sand-500 mt-1">
                A klubot támogató cégek, szervezetek és magánszemélyek kezelése.
            </p>
        </div>
        <a href="/tamogatok" class="btn btn-secondary btn-sm">
            Nyilvános oldal megtekintése
        </a>
    </div>

    <?php if ($supporters !== []): ?>
        <p class="text-sm text-sand-500 mt-2">
            <?= (int) ($summary['total'] ?? 0) ?> támogató
            &middot; <?= (int) ($summary['companies'] ?? 0) ?> cég
            &middot; <?= (int) ($summary['individuals'] ?? 0) ?> magánszemély
        </p>
    <?php endif; ?>
</header>

<!-- Új támogató felvitele -->
<section class="card p-6 mb-7" aria-labelledby="new-supporter-heading">
    <h2 id="new-supporter-heading" class="font-semibold text-billiard-green-900 mb-4">Új támogató hozzáadása</h2>

    <?php if (isset($errors['new'])): ?>
        <div class="alert alert-error mb-5" role="alert">
            <svg fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m9-.75a9 9 0 11-18 0 9 9 0 0118 0zm-9 3.75h.008v.008H12v-.008z"/>
            </svg>
            <span class="text-sm"><?= e($errors['new']) ?></span>
        </div>
    <?php endif; ?>

    <form method="POST" action="/admin/tamogatok/uj" enctype="multipart/form-data" class="space-y-4" novalidate>
        <div class="grid gap-4 sm:grid-cols-3">
            <div>
                <label for="supporter_type" class="label">Támogató típusa</label>
                <select id="supporter_type" name="supporter_type" class="field js-supporter-type">
                    <?php foreach (SupporterService::TYPES as $typeValue => $typeLabel): ?>
                        <option value="<?= e($typeValue) ?>" <?= $newType === $typeValue ? 'selected' : '' ?>>
                            <?= e($typeLabel) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div>
                <label for="tier" class="label">Támogatási fokozat</label>
                <select id="tier" name="tier" class="field">
                    <?php foreach (SupporterService::TIERS as $tierValue => $tierLabel): ?>
                        <option value="<?= e($tierValue) ?>" <?= $newTier === $tierValue ? 'selected' : '' ?>>
                            <?= e($tierLabel) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div>
                <label for="sort_order" class="label">Sorrendszám</label>
                <input type="number" id="sort_order" name="sort_order"
                       value="<?= e((string) ($data['sortOrder'] ?? '0')) ?>"
                       min="-9999" max="9999" class="field" aria-describedby="sort-hint">
                <p id="sort-hint" class="field-hint">Azonos fokozaton belül a kisebb számú kerül előre.</p>
            </div>
        </div>

        <div>
            <label for="name" class="label">Név (cég vagy magánszemély neve)</label>
            <input type="text" id="name" name="name" required maxlength="160"
                   value="<?= e((string) ($data['name'] ?? '')) ?>"
                   placeholder="pl. Példa Építő Kft. vagy Kovács János"
                   class="<?= $newNameFieldClass ?> js-supporter-name">
        </div>

        <!-- Cég-specifikus mezők (magánszemélynél automatikusan elrejtve) -->
        <div class="<?= $newCompanyFieldsClass ?>">
            <p class="text-xs font-semibold uppercase tracking-wider text-sand-500">
                Céges kiegészítő adatok (opcionális)
            </p>

            <div class="grid gap-4 sm:grid-cols-2">
                <div>
                    <label for="website_url" class="label">Weboldal címe</label>
                    <input type="url" id="website_url" name="website_url" maxlength="500"
                           value="<?= e((string) ($data['websiteUrl'] ?? '')) ?>"
                           placeholder="https://pelda.hu"
                           class="field" aria-describedby="website-hint">
                    <p id="website-hint" class="field-hint">Csak http:// vagy https:// kezdettel.</p>
                </div>

                <div>
                    <label for="logo" class="label">Céglogó feltöltése</label>
                    <input type="file" id="logo" name="logo"
                           accept="image/jpeg,image/png,image/gif,image/webp"
                           class="field text-sm" aria-describedby="logo-hint">
                    <p id="logo-hint" class="field-hint">JPEG, PNG, GIF vagy WebP, legfeljebb 5 MB.</p>
                </div>
            </div>
        </div>

        <div>
            <label for="description" class="label">Rövid leírás vagy megjegyzés (opcionális)</label>
            <textarea id="description" name="description" rows="3" maxlength="600"
                      placeholder="pl. A szezon kupáinak és díjainak felajánlója"
                      class="field"><?= e((string) ($data['description'] ?? '')) ?></textarea>
            <p class="field-hint">Legfeljebb 600 karakter.</p>
        </div>

        <button type="submit" class="btn btn-primary">
            <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="M12 6v12m6-6H6"/>
            </svg>
            Támogató felvétele
        </button>
    </form>
</section>

<!-- Felvett támogatók listája -->
<?php if ($supporters === []): ?>
    <div class="empty-state">
        <span class="empty-state-icon">
            <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="1.6" viewBox="0 0 24 24" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="M21 8.25c0-2.485-2.099-4.5-4.688-4.5-1.935 0-3.597 1.126-4.312 2.733-.715-1.607-2.377-2.733-4.313-2.733C5.1 3.75 3 5.765 3 8.25c0 7.22 9 12 9 12s9-4.78 9-12z"/>
            </svg>
        </span>
        <p class="font-semibold text-sand-900">Még nincs felvett támogató</p>
        <p class="text-sm text-sand-500 mt-1 max-w-sm">
            A fenti űrlapon vehetsz fel cégeket, szervezeteket és magánszemélyeket is.
        </p>
    </div>

<?php else: ?>
    <div class="space-y-4">
        <?php foreach ($supporters as $supporter): ?>
            <?php
            $supporterId = (string) $supporter['id'];
            $hasError = isset($errors[$supporterId]);
            $type = (string) ($supporter['supporter_type'] ?? SupporterService::TYPE_COMPANY);
            $isCompany = $type === SupporterService::TYPE_COMPANY;
            $typeLabel = SupporterService::TYPES[$type] ?? 'Támogató';

            $tier = (string) ($supporter['tier'] ?? SupporterService::TIER_SUPPORTER);
            $tierLabel = SupporterService::TIERS[$tier] ?? 'Támogató';

            $logoPath = trim((string) ($supporter['logo_path'] ?? ''));
            $websiteUrl = trim((string) ($supporter['website_url'] ?? ''));
            $description = trim((string) ($supporter['description'] ?? ''));
            $sortOrder = (int) ($supporter['sort_order'] ?? 0);

            $tierBadgeClass = match ($tier) {
                SupporterService::TIER_MAIN => 'badge badge-gold',
                SupporterService::TIER_FEATURED => 'badge badge-green',
                default => 'badge badge-neutral',
            };

            $typeBadgeClass = $isCompany
                ? 'inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-xs font-semibold bg-billiard-green-900 text-white'
                : 'inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-xs font-semibold bg-sand-200 text-sand-800';

            $editCompanyFieldsClass = 'space-y-3 p-4 rounded-xl bg-white border border-sand-200 js-company-fields'
                . ($isCompany ? '' : ' hidden');
            $editNameClass = 'field' . ($hasError ? ' field-error' : '');
            ?>
            <section class="card p-6" aria-labelledby="supporter-<?= e($supporterId) ?>">
                <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-4">
                    <div class="flex items-start gap-4 min-w-0">
                        <?php if ($isCompany && $logoPath !== ''): ?>
                            <div class="grid place-items-center w-14 h-14 shrink-0 rounded-xl bg-white border border-sand-200 p-1.5 overflow-hidden">
                                <img src="<?= e(publicAsset($logoPath)) ?>"
                                     alt="<?= e($supporter['name']) ?> logó"
                                     class="max-w-full max-h-full object-contain">
                            </div>
                        <?php else: ?>
                            <div class="grid place-items-center w-14 h-14 shrink-0 rounded-xl bg-sand-100 text-sand-600 border border-sand-200" aria-hidden="true">
                                <?php if ($isCompany): ?>
                                    <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="1.6" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M3.75 21h16.5M4.5 3h15M5.25 3v18m13.5-18v18M9 6.75h1.5m-1.5 3h1.5m-1.5 3h1.5m3-6H15m-1.5 3H15m-1.5 3H15M9 21v-3.375c0-.621.504-1.125 1.125-1.125h3.75c.621 0 1.125.504 1.125 1.125V21"/>
                                    </svg>
                                <?php else: ?>
                                    <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="1.6" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 6a3.75 3.75 0 11-7.5 0 3.75 3.75 0 017.5 0zM4.501 20.118a7.5 7.5 0 0114.998 0A17.933 17.933 0 0112 21.75c-2.676 0-5.216-.584-7.499-1.632z"/>
                                    </svg>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>

                        <div class="min-w-0">
                            <div class="flex flex-wrap items-center gap-1.5 mb-1">
                                <span class="<?= $typeBadgeClass ?>"><?= e($typeLabel) ?></span>
                                <span class="<?= $tierBadgeClass ?>"><?= e($tierLabel) ?></span>
                                <?php if ($sortOrder !== 0): ?>
                                    <span class="text-xs text-sand-500">Sorrend: <?= $sortOrder ?></span>
                                <?php endif; ?>
                            </div>

                            <h2 id="supporter-<?= e($supporterId) ?>" class="font-semibold text-lg text-billiard-green-900 break-words">
                                <?= e($supporter['name']) ?>
                            </h2>

                            <?php if ($description !== ''): ?>
                                <p class="text-sm text-sand-600 mt-1 whitespace-pre-line"><?= e($description) ?></p>
                            <?php endif; ?>

                            <?php if ($isCompany && $websiteUrl !== ''): ?>
                                <a href="<?= e($websiteUrl) ?>" target="_blank" rel="noopener noreferrer"
                                   class="inline-flex items-center gap-1.5 text-sm text-billiard-green-600 hover:underline mt-2 break-all">
                                    <?= e($websiteUrl) ?>
                                    <svg class="w-3.5 h-3.5 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M13.5 6H5.25A2.25 2.25 0 003 8.25v10.5A2.25 2.25 0 005.25 21h10.5A2.25 2.25 0 0018 18.75V10.5m-10.5 6L21 3m0 0h-5.25M21 3v5.25"/>
                                    </svg>
                                </a>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="flex items-center gap-2 shrink-0">
                        <form method="POST" action="/admin/tamogatok/<?= e($supporterId) ?>/torol"
                              data-confirm="Biztosan törlöd a(z) &quot;<?= e($supporter['name']) ?>&quot; támogatót?">
                            <button type="submit" class="btn btn-danger btn-sm">Törlés</button>
                        </form>
                    </div>
                </div>

                <!-- Szerkesztő panel -->
                <details class="mt-4" <?= ($hasError || $editId === $supporterId) ? 'open' : '' ?>>
                    <summary class="btn btn-secondary btn-sm w-fit">Szerkesztés</summary>

                    <form method="POST" action="/admin/tamogatok/<?= e($supporterId) ?>/szerkeszt"
                          enctype="multipart/form-data"
                          class="space-y-3 mt-3 p-4 rounded-xl bg-sand-50 border border-sand-200" novalidate>
                        <?php if ($hasError): ?>
                            <p class="field-message" role="alert"><?= e($errors[$supporterId]) ?></p>
                        <?php endif; ?>

                        <div class="grid gap-3 sm:grid-cols-3">
                            <div>
                                <label for="type-<?= e($supporterId) ?>" class="label">Támogató típusa</label>
                                <select id="type-<?= e($supporterId) ?>" name="supporter_type" class="field js-supporter-type">
                                    <?php foreach (SupporterService::TYPES as $typeValue => $tLabel): ?>
                                        <option value="<?= e($typeValue) ?>" <?= $type === $typeValue ? 'selected' : '' ?>>
                                            <?= e($tLabel) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div>
                                <label for="tier-<?= e($supporterId) ?>" class="label">Támogatási fokozat</label>
                                <select id="tier-<?= e($supporterId) ?>" name="tier" class="field">
                                    <?php foreach (SupporterService::TIERS as $tierValue => $trLabel): ?>
                                        <option value="<?= e($tierValue) ?>" <?= $tier === $tierValue ? 'selected' : '' ?>>
                                            <?= e($trLabel) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div>
                                <label for="sort-<?= e($supporterId) ?>" class="label">Sorrendszám</label>
                                <input type="number" id="sort-<?= e($supporterId) ?>" name="sort_order"
                                       value="<?= $sortOrder ?>" min="-9999" max="9999" class="field">
                            </div>
                        </div>

                        <div>
                            <label for="name-<?= e($supporterId) ?>" class="label">Név</label>
                            <input type="text" id="name-<?= e($supporterId) ?>" name="name" required maxlength="160"
                                   value="<?= e($supporter['name']) ?>"
                                   class="<?= $editNameClass ?> js-supporter-name">
                        </div>

                        <div class="<?= $editCompanyFieldsClass ?>">
                            <div class="grid gap-3 sm:grid-cols-2">
                                <div>
                                    <label for="website-<?= e($supporterId) ?>" class="label">Weboldal címe</label>
                                    <input type="url" id="website-<?= e($supporterId) ?>" name="website_url" maxlength="500"
                                           value="<?= e($websiteUrl) ?>"
                                           placeholder="https://pelda.hu" class="field">
                                </div>

                                <div>
                                    <label for="logo-<?= e($supporterId) ?>" class="label">
                                        <?= $logoPath !== '' ? 'Logó cseréje' : 'Céglogó feltöltése' ?>
                                    </label>
                                    <input type="file" id="logo-<?= e($supporterId) ?>" name="logo"
                                           accept="image/jpeg,image/png,image/gif,image/webp"
                                           class="field text-sm">
                                </div>
                            </div>

                            <?php if ($logoPath !== ''): ?>
                                <label class="inline-flex items-center gap-2 text-sm text-sand-700 cursor-pointer">
                                    <input type="checkbox" name="remove_logo" value="1"
                                           class="w-4 h-4 rounded border-sand-300 text-billiard-green-700">
                                    <span>Jelenlegi logó eltávolítása</span>
                                </label>
                            <?php endif; ?>
                        </div>

                        <div>
                            <label for="desc-<?= e($supporterId) ?>" class="label">Rövid leírás vagy megjegyzés</label>
                            <textarea id="desc-<?= e($supporterId) ?>" name="description" rows="3" maxlength="600"
                                      class="field"><?= e($description) ?></textarea>
                        </div>

                        <button type="submit" class="btn btn-primary btn-sm">Mentés</button>
                    </form>
                </details>
            </section>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
