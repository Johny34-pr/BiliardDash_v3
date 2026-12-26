<?php

declare(strict_types=1);

namespace App\Models;

use PDO;

class News
{
    public function __construct(private PDO $db)
    {
    }

    /**
     * Legfrissebb hírek lekérdezése publikálási dátum szerint csökkenő sorrendben.
     *
     * @return array<array{id:string, title:string, summary:?string, published_at:string, created_at:string, updated_at:string}>
     */
    /**
     * A hírek száma.
     *
     * Az áttekintő korábban a teljes híranyagot betöltötte, csak hogy
     * megszámolja - ez a lekérdezés csak a számot kéri le.
     */
    public function countAll(): int
    {
        return (int) $this->db->query('SELECT COUNT(*) FROM news')->fetchColumn();
    }

    public function findLatest(int $limit = 10): array
    {
        $stmt = $this->db->prepare(
            'SELECT id, title, summary, published_at, created_at, updated_at
             FROM news
             ORDER BY published_at DESC
             LIMIT :limit'
        );
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll();
    }

    /**
     * A nyilvános hírarchívum rendezési módjai.
     *
     * Fehérlista: az ORDER BY nem köthető paraméterként, ezért a látogatótól
     * érkező érték csak kulcsként választhat ezek közül, SQL-be soha nem kerül.
     * Az id a végső szint, hogy az azonos dátumú vagy című hírek sorrendje
     * stabil legyen - rendezés nélkül lapozáskor ugyanaz a hír két oldalon is
     * megjelenhetne.
     */
    public const SORTS = [
        'legujabb' => 'published_at DESC, id DESC',
        'legregebbi' => 'published_at ASC, id ASC',
        'cim' => 'title ASC, published_at DESC, id DESC',
        'cim-forditott' => 'title DESC, published_at DESC, id DESC',
    ];

    public const DEFAULT_SORT = 'legujabb';

    /**
     * Hírek keresése a címben és a tartalomban, rendezve és lapozva.
     *
     * Üres keresőszóval a teljes lista jön vissza, így a nyilvános oldalnak
     * nem kell kétféle lekérdezést hívnia. Ismeretlen rendezési kulcsnál az
     * alapértelmezés (legújabb elöl) érvényes.
     *
     * @return array<array{id:string, title:string, summary:?string, published_at:string, created_at:string, updated_at:string}>
     */
    public function search(?string $term, string $sort, int $limit, int $offset): array
    {
        [$where, $params] = $this->searchCondition($term);
        $order = self::SORTS[$sort] ?? self::SORTS[self::DEFAULT_SORT];

        $stmt = $this->db->prepare(
            'SELECT id, title, summary, published_at, created_at, updated_at
             FROM news
             ' . $where . '
             ORDER BY ' . $order . '
             LIMIT :limit OFFSET :offset'
        );

        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value);
        }

        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll();
    }

    /**
     * A keresésre illeszkedő hírek száma (a lapozáshoz).
     */
    public function countSearch(?string $term): int
    {
        [$where, $params] = $this->searchCondition($term);

        $stmt = $this->db->prepare('SELECT COUNT(*) FROM news ' . $where);
        $stmt->execute($params);

        return (int) $stmt->fetchColumn();
    }

    /**
     * A keresés WHERE feltétele és a paraméterei.
     *
     * A tartalomban is keres, mert a summary csak az első 200 karakter: egy
     * a cikk végén szereplő névre különben nem lenne találat. A szerkesztő
     * nyers karaktereket ment (entity_encoding: 'raw'), így az ékezetes szó
     * a tartalomban is úgy áll, ahogy a látogató beírja.
     *
     * Két külön elnevezett paraméter, mert kikapcsolt emulált prepare mellett
     * a MySQL nem enged kétszer felhasznált helyőrzőt (lásd Broadcast).
     *
     * @return array{0:string, 1:array<string, string>}
     */
    private function searchCondition(?string $term): array
    {
        $term = trim((string) $term);

        if ($term === '') {
            return ['', []];
        }

        // A LIKE jokerek hatástalanítása; a felkiáltójel escape karakter
        // MySQL-ben és SQLite-ban is ugyanazt jelenti (lásd Broadcast)
        $pattern = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term) . '%';

        return [
            "WHERE (title LIKE :term_title ESCAPE '!'
                    OR content LIKE :term_content ESCAPE '!')",
            [
                ':term_title' => $pattern,
                ':term_content' => $pattern,
            ],
        ];
    }

    /**
     * Egy hír lekérdezése ID alapján.
     *
     * @return array{id:string, title:string, content:string, summary:?string, published_at:string, created_at:string, updated_at:string}|null
     */
    public function findById(string $id): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT id, title, content, summary, published_at, created_at, updated_at
             FROM news
             WHERE id = :id'
        );
        $stmt->execute([':id' => $id]);

        $result = $stmt->fetch();
        return $result !== false ? $result : null;
    }

    /**
     * Új hír létrehozása.
     */
    public function create(string $id, string $title, string $content, string $summary, string $publishedAt): bool
    {
        $stmt = $this->db->prepare(
            'INSERT INTO news (id, title, content, summary, published_at)
             VALUES (:id, :title, :content, :summary, :published_at)'
        );

        return $stmt->execute([
            ':id' => $id,
            ':title' => $title,
            ':content' => $content,
            ':summary' => $summary,
            ':published_at' => $publishedAt,
        ]);
    }

    /**
     * Hír frissítése.
     */
    public function update(string $id, string $title, string $content, string $summary): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE news
             SET title = :title, content = :content, summary = :summary
             WHERE id = :id'
        );

        return $stmt->execute([
            ':id' => $id,
            ':title' => $title,
            ':content' => $content,
            ':summary' => $summary,
        ]);
    }

    /**
     * Hír törlése.
     */
    public function delete(string $id): bool
    {
        $stmt = $this->db->prepare('DELETE FROM news WHERE id = :id');

        return $stmt->execute([':id' => $id]);
    }
}
