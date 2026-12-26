<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Database;
use App\Services\SupporterService;

/**
 * Támogatók nyilvános oldala - cégek, szervezetek és magánszemélyek közös listában.
 *
 * A támogatók támogatási fokozat szerint rendezve (Főtámogató, Kiemelt támogató,
 * Támogató), kártyákon jelennek meg, minden kártyán egyértelmű típus-jelvénnyel
 * (Cég / Magánszemély). Opcionálisan szűrhető a ?tipus=ceg vagy
 * ?tipus=maganszemely paraméterrel.
 */
class SupporterController
{
    private SupporterService $supporterService;

    public function __construct()
    {
        $this->supporterService = new SupporterService(Database::getConnection());
    }

    /**
     * Támogatók listázása - GET /tamogatok
     */
    public function index(): void
    {
        $rawFilter = trim((string) ($_GET['tipus'] ?? ''));

        $activeType = match ($rawFilter) {
            'ceg' => SupporterService::TYPE_COMPANY,
            'maganszemely' => SupporterService::TYPE_INDIVIDUAL,
            default => null,
        };

        $activeFilterSlug = match ($activeType) {
            SupporterService::TYPE_COMPANY => 'ceg',
            SupporterService::TYPE_INDIVIDUAL => 'maganszemely',
            default => '',
        };

        $supporters = $this->supporterService->getAll($activeType);
        $summary = $this->supporterService->getSummary();

        $pageTitle = match ($activeType) {
            SupporterService::TYPE_COMPANY => 'Támogatók (Cégek) - Okányi Biliárd Klub',
            SupporterService::TYPE_INDIVIDUAL => 'Támogatók (Magánszemélyek) - Okányi Biliárd Klub',
            default => 'Támogatók - Okányi Biliárd Klub',
        };

        $metaDescription = 'Az Okányi Biliárd Klub támogatói: azok a cégek, szervezetek és '
            . 'magánszemélyek, akik hozzájárulásukkal segítik a klub működését és versenyeinket.';

        // A szűrt nézet ugyanannak a listának a részhalmaza, ezért a teljes lista az indexelhető
        if ($activeType !== null) {
            $noIndex = true;
        }

        ob_start();
        require __DIR__ . '/../Views/supporters/index.php';
        $content = ob_get_clean();

        require __DIR__ . '/../Views/layouts/main.php';
    }
}
