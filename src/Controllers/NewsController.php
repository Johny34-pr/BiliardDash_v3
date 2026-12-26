<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Database;
use App\Models\News;
use App\Services\NewsService;

class NewsController
{
    /** Hírek száma egy oldalon az archívumban */
    private const PER_PAGE = 10;

    /** A rendezési módok felirata a választóhoz, a News::SORTS kulcsaival */
    public const SORT_LABELS = [
        'legujabb' => 'Legújabb elöl',
        'legregebbi' => 'Legrégebbi elöl',
        'cim' => 'Cím szerint (A-Z)',
        'cim-forditott' => 'Cím szerint (Z-A)',
    ];

    private NewsService $newsService;

    public function __construct()
    {
        $this->newsService = new NewsService(Database::getConnection());
    }

    /**
     * Hírarchívum kereséssel, rendezéssel és lapozással - GET /hirek
     *
     * Paraméterek: ?kereses=... a keresőszó, ?rendezes=... a sorrend
     * (a SORT_LABELS kulcsai), ?oldal=N a lapozás. A felépítés a
     * közvetítések oldaláét követi.
     */
    public function index(): void
    {
        $term = mb_substr(trim((string) ($_GET['kereses'] ?? '')), 0, 100);

        $sort = (string) ($_GET['rendezes'] ?? News::DEFAULT_SORT);
        if (!array_key_exists($sort, News::SORTS)) {
            $sort = News::DEFAULT_SORT;
        }

        $total = $this->newsService->countSearchNews($term);
        $totalPages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min(max(1, (int) ($_GET['oldal'] ?? 1)), $totalPages);
        $offset = ($page - 1) * self::PER_PAGE;

        $news = $this->newsService->searchNews($term, $sort, self::PER_PAGE, $offset);

        // A "nincs találat" és a "még nincs hír" más üres állapot
        $libraryCount = $term !== '' ? $this->newsService->countNews() : $total;

        // A lapozás megőrzi a keresést és a rendezést. Az alapértelmezett
        // rendezés kimarad, hogy a cím rövid és egyértelmű maradjon.
        $queryParams = [];
        if ($term !== '') {
            $queryParams['kereses'] = $term;
        }
        if ($sort !== News::DEFAULT_SORT) {
            $queryParams['rendezes'] = $sort;
        }
        $searchQuery = $queryParams !== [] ? '?' . http_build_query($queryParams) : '';

        $sortLabels = self::SORT_LABELS;

        $pageTitle = $term !== ''
            ? 'Hírek - keresés: ' . $term . ' - Okányi Biliárd Klub'
            : ($page > 1
                ? "Hírek ({$page}. oldal) - Okányi Biliárd Klub"
                : 'Hírek - Okányi Biliárd Klub');

        $metaDescription = 'Az Okányi Biliárd Klub összes híre és versenybeszámolója, '
            . 'kereshető és dátum vagy cím szerint rendezhető archívumban.';

        // A keresés és a nem alapértelmezett rendezés ugyanazokat a híreket
        // mutatja más formában, ezért nem indexelendő. Lapozásnál az adott
        // lap önmagára kanonizál.
        if ($term !== '' || $sort !== News::DEFAULT_SORT) {
            $noIndex = true;
        } elseif ($page > 1) {
            $canonical = siteUrl('/hirek') . '?oldal=' . $page;
        }

        ob_start();
        require __DIR__ . '/../Views/news/index.php';
        $content = ob_get_clean();

        require __DIR__ . '/../Views/layouts/main.php';
    }

    public function show(string $id): void
    {
        $news = $this->newsService->getNewsById($id);

        if ($news === null) {
            http_response_code(404);
            require __DIR__ . '/../Views/errors/404.php';
            return;
        }

        // A címet nyersen adjuk át: az escape-elés a head partial dolga.
        // Kétszeres e() hívásból korábban "&amp;" jelent meg a fülön.
        $pageTitle = $news['title'] . ' - Okányi Biliárd Klub';

        // A hír bevezetője adja a keresőnek és a megosztásnak a leírást.
        // A summary már tag- és entitásmentes szöveg (NewsService), csak
        // a hosszát kell a keresők által megjelenített méretre vágni.
        $metaDescription = $this->buildDescription($news);
        $ogType = 'article';

        // Strukturált adat: így a hír cikként, dátummal jelenhet meg
        // a találati listában.
        $structuredData = [
            '@context' => 'https://schema.org',
            '@type' => 'NewsArticle',
            'headline' => $news['title'],
            'description' => $metaDescription,
            'datePublished' => date(DATE_ATOM, strtotime($news['published_at'])),
            'dateModified' => date(DATE_ATOM, strtotime($news['updated_at'] ?? $news['published_at'])),
            'mainEntityOfPage' => siteUrl('/hirek/' . $news['id']),
            'publisher' => [
                '@type' => 'Organization',
                'name' => 'Okányi Biliárd Klub',
                'url' => siteUrl('/'),
            ],
        ];

        // Render view within layout
        ob_start();
        require __DIR__ . '/../Views/news/show.php';
        $content = ob_get_clean();

        require __DIR__ . '/../Views/layouts/main.php';
    }

    /**
     * Oldalleírás előállítása egy hírből.
     *
     * A keresők kb. 160 karaktert jelenítenek meg, ezért ennél hosszabb
     * szöveget szóhatáron vágunk, hogy ne szakadjon félbe egy szó.
     * Ha nincs bevezető (régi rekord), a címre esünk vissza.
     */
    private function buildDescription(array $news): string
    {
        $summary = trim((string) ($news['summary'] ?? ''));

        if ($summary === '') {
            return $news['title'];
        }

        if (mb_strlen($summary) <= 160) {
            return $summary;
        }

        $cut = mb_substr($summary, 0, 160);
        $lastSpace = mb_strrpos($cut, ' ');

        if ($lastSpace !== false && $lastSpace > 100) {
            $cut = mb_substr($cut, 0, $lastSpace);
        }

        return rtrim($cut, " ,.;:-") . '…';
    }
}
