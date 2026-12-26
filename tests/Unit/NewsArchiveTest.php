<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controllers\NewsController;
use App\Core\Database;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * A /hirek archívum: az összes hír kereséssel, rendezéssel és lapozással.
 */
class NewsArchiveTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

        $this->pdo->exec('
            CREATE TABLE news (
                id TEXT PRIMARY KEY,
                title TEXT NOT NULL,
                content TEXT NOT NULL,
                summary TEXT,
                published_at TEXT NOT NULL,
                created_at TEXT DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT DEFAULT CURRENT_TIMESTAMP
            )
        ');

        // A layout a navigációhoz és a menühöz ezeket is megkérdezi
        $this->pdo->exec('CREATE TABLE site_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT)');
        $this->pdo->exec('
            CREATE TABLE broadcasts (
                id TEXT PRIMARY KEY,
                competition_id TEXT DEFAULT NULL,
                title TEXT NOT NULL,
                url TEXT NOT NULL,
                broadcast_date TEXT NOT NULL,
                is_live INTEGER NOT NULL DEFAULT 0
            )
        ');

        Database::setConnection($this->pdo);

        if (session_status() === PHP_SESSION_NONE) {
            @session_start();
        }

        $_GET = [];
    }

    protected function tearDown(): void
    {
        $_GET = [];
        Database::resetConnection();
    }

    private function insertNews(string $id, string $title, string $content, string $publishedAt): void
    {
        $this->pdo->prepare(
            'INSERT INTO news (id, title, content, summary, published_at) VALUES (?, ?, ?, ?, ?)'
        )->execute([$id, $title, $content, strip_tags($content), $publishedAt]);
    }

    /** @param array<string, string> $query */
    private function render(array $query = []): string
    {
        $_GET = $query;

        ob_start();
        (new NewsController())->index();

        return (string) ob_get_clean();
    }

    /**
     * A hírkártyák azonosítói a megjelenés sorrendjében.
     *
     * @return list<string>
     */
    private function newsIdsInOrder(string $output): array
    {
        preg_match_all('#href="/hirek/([^"/]+)"#', $output, $matches);

        return $matches[1];
    }

    private function seedThree(): void
    {
        $this->insertNews('a', 'Bajnoki forduló', '<p>Eredmények a hétvégéről.</p>', '2025-01-10 10:00:00');
        $this->insertNews('b', 'Okány Kupa beszámoló', '<p>Nagy siker volt.</p>', '2025-03-05 10:00:00');
        $this->insertNews('c', 'Cserebere nap', '<p>A győztes Kovács Péter lett.</p>', '2025-02-01 10:00:00');
    }

    public function testListsAllNewsNewestFirstByDefault(): void
    {
        $this->seedThree();

        $output = $this->render();

        $this->assertSame(['b', 'c', 'a'], $this->newsIdsInOrder($output));
        $this->assertStringContainsString('<title>Hírek - Okányi Biliárd Klub</title>', $output);
        $this->assertStringContainsString('name="rendezes"', $output);
        $this->assertStringContainsString('name="kereses"', $output);
    }

    public function testSortsOldestFirst(): void
    {
        $this->seedThree();

        $output = $this->render(['rendezes' => 'legregebbi']);

        $this->assertSame(['a', 'c', 'b'], $this->newsIdsInOrder($output));
        $this->assertMatchesRegularExpression('#<option value="legregebbi"\s+selected>#', $output);
    }

    public function testSortsByTitleBothWays(): void
    {
        $this->seedThree();

        $this->assertSame(['a', 'c', 'b'], $this->newsIdsInOrder($this->render(['rendezes' => 'cim'])));
        $this->assertSame(['b', 'c', 'a'], $this->newsIdsInOrder($this->render(['rendezes' => 'cim-forditott'])));
    }

    /**
     * Ismeretlen rendezési érték nem kerülhet az SQL-be: az alapértelmezett
     * sorrend érvényes helyette.
     */
    public function testUnknownSortFallsBackToNewestFirst(): void
    {
        $this->seedThree();

        $output = $this->render(['rendezes' => 'title; DROP TABLE news']);

        $this->assertSame(['b', 'c', 'a'], $this->newsIdsInOrder($output));
        $this->assertSame(3, (int) $this->pdo->query('SELECT COUNT(*) FROM news')->fetchColumn());
    }

    public function testSearchMatchesTitle(): void
    {
        $this->seedThree();

        $output = $this->render(['kereses' => 'kupa']);

        $this->assertSame(['b'], $this->newsIdsInOrder($output));
        $this->assertStringContainsString('1 hír a keresésre', $output);
        $this->assertStringContainsString('name="robots" content="noindex', $output);
    }

    /**
     * A tartalomban is keres, nem csak a címben és a 200 karakteres
     * összefoglalóban.
     */
    public function testSearchMatchesContent(): void
    {
        $this->seedThree();

        $output = $this->render(['kereses' => 'Kovács']);

        $this->assertSame(['c'], $this->newsIdsInOrder($output));
    }

    public function testSearchTreatsLikeWildcardsLiterally(): void
    {
        $this->seedThree();
        $this->insertNews('d', '100% részvétel', '<p>Mindenki ott volt.</p>', '2025-04-01 10:00:00');

        $this->assertSame(['d'], $this->newsIdsInOrder($this->render(['kereses' => '100%'])));
        $this->assertSame([], $this->newsIdsInOrder($this->render(['kereses' => '_'])));
    }

    public function testSearchWithoutResultShowsNoResultState(): void
    {
        $this->seedThree();

        $output = $this->render(['kereses' => '<b>nincs ilyen</b>']);

        $this->assertSame([], $this->newsIdsInOrder($output));
        $this->assertStringContainsString('Nincs találat', $output);
        $this->assertStringContainsString('Mind a 3 hír', $output);
        $this->assertStringNotContainsString('<b>nincs ilyen</b>', $output);
        $this->assertStringContainsString('&lt;b&gt;nincs ilyen&lt;/b&gt;', $output);
    }

    public function testEmptyArchiveShowsEmptyState(): void
    {
        $output = $this->render();

        $this->assertStringContainsString('Jelenleg nincsenek hírek', $output);
        $this->assertStringNotContainsString('Nincs találat', $output);
    }

    /**
     * Lapozás: 10 hír egy oldalon, és a lapozó hivatkozásai megőrzik a
     * keresést és a rendezést.
     */
    public function testPaginationKeepsSearchAndSort(): void
    {
        for ($i = 1; $i <= 23; $i++) {
            $day = sprintf('%02d', $i);
            $this->insertNews("n{$i}", "Klubhír {$i}", '<p>Tartalom</p>', "2025-05-{$day} 10:00:00");
        }

        $first = $this->render(['kereses' => 'Klubhír', 'rendezes' => 'legregebbi']);
        $this->assertCount(10, $this->newsIdsInOrder($first));
        $this->assertSame('n1', $this->newsIdsInOrder($first)[0]);
        $this->assertStringContainsString('1 / 3', $first);
        $this->assertStringContainsString(
            'href="/hirek?kereses=Klubh%C3%ADr&amp;rendezes=legregebbi&amp;oldal=2"',
            $first
        );

        $last = $this->render(['kereses' => 'Klubhír', 'rendezes' => 'legregebbi', 'oldal' => '3']);
        $this->assertSame(['n21', 'n22', 'n23'], $this->newsIdsInOrder($last));
        $this->assertStringContainsString('oldal=2"', $last);

        // Túl nagy lapszám az utolsó lapra esik vissza
        $beyond = $this->render(['oldal' => '99']);
        $this->assertSame(['n3', 'n2', 'n1'], $this->newsIdsInOrder($beyond));
    }

    public function testSecondPageWithoutFilterHasOwnCanonical(): void
    {
        for ($i = 1; $i <= 11; $i++) {
            $day = sprintf('%02d', $i);
            $this->insertNews("n{$i}", "Hír {$i}", '<p>Tartalom</p>', "2025-05-{$day} 10:00:00");
        }

        $output = $this->render(['oldal' => '2']);

        $this->assertMatchesRegularExpression('#rel="canonical" href="[^"]*/hirek\?oldal=2"#', $output);
        $this->assertStringContainsString('name="robots" content="index, follow', $output);
    }
}
