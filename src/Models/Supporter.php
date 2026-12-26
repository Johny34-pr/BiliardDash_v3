<?php

declare(strict_types=1);

namespace App\Models;

use PDO;

/**
 * Támogatók (cégek, szervezetek és magánszemélyek) adatbázis-műveletei.
 *
 * A lista rendezése háromszintű:
 *   1. Támogatási fokozat (Főtámogató → Kiemelt támogató → Támogató)
 *   2. Egyéni sorrendszám (sort_order, kisebb szám elöl)
 *   3. Név szerinti ábécésorrend
 */
class Supporter
{
    private const COLUMNS = 'id, name, supporter_type, tier, description,
                    website_url, logo_path, sort_order, created_at, updated_at';

    /**
     * A CASE kifejezés MySQL-ben és SQLite-ban is azonosan működik, így a
     * tesztek és az éles környezet rendezése nem tér el egymástól.
     */
    private const ORDER = "ORDER BY
                    CASE tier
                        WHEN 'main' THEN 1
                        WHEN 'featured' THEN 2
                        ELSE 3
                    END ASC,
                    sort_order ASC,
                    name ASC,
                    created_at ASC";

    public function __construct(private PDO $db)
    {
    }

    /**
     * Összes támogató lekérdezése, opcionálisan típus szerint szűrve.
     *
     * @param string|null $type 'company', 'individual' vagy null a teljes listához
     * @return array<array<string, mixed>>
     */
    public function findAll(?string $type = null): array
    {
        if ($type !== null && $type !== '') {
            $stmt = $this->db->prepare(
                'SELECT ' . self::COLUMNS . '
                 FROM supporters
                 WHERE supporter_type = :type
                 ' . self::ORDER
            );
            $stmt->execute([':type' => $type]);

            return $stmt->fetchAll();
        }

        $stmt = $this->db->query(
            'SELECT ' . self::COLUMNS . '
             FROM supporters
             ' . self::ORDER
        );

        return $stmt->fetchAll();
    }

    /**
     * Egy támogató lekérdezése azonosító alapján.
     *
     * @return array<string, mixed>|null
     */
    public function findById(string $id): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT ' . self::COLUMNS . '
             FROM supporters
             WHERE id = :id'
        );
        $stmt->execute([':id' => $id]);

        $result = $stmt->fetch();

        return $result !== false ? $result : null;
    }

    /**
     * Összesítés típusok szerint egyetlen lekérdezésből.
     *
     * @return array{total:int, companies:int, individuals:int}
     */
    public function summary(): array
    {
        $row = $this->db->query(
            "SELECT
                COUNT(*) AS total,
                COALESCE(SUM(CASE WHEN supporter_type = 'company' THEN 1 ELSE 0 END), 0) AS companies,
                COALESCE(SUM(CASE WHEN supporter_type = 'individual' THEN 1 ELSE 0 END), 0) AS individuals
             FROM supporters"
        )->fetch();

        return [
            'total' => (int) ($row['total'] ?? 0),
            'companies' => (int) ($row['companies'] ?? 0),
            'individuals' => (int) ($row['individuals'] ?? 0),
        ];
    }

    public function create(
        string $id,
        string $name,
        string $supporterType,
        string $tier,
        ?string $description,
        ?string $websiteUrl,
        ?string $logoPath,
        int $sortOrder
    ): bool {
        $stmt = $this->db->prepare(
            'INSERT INTO supporters
                (id, name, supporter_type, tier, description, website_url, logo_path, sort_order)
             VALUES
                (:id, :name, :supporter_type, :tier, :description, :website_url, :logo_path, :sort_order)'
        );

        return $stmt->execute([
            ':id' => $id,
            ':name' => $name,
            ':supporter_type' => $supporterType,
            ':tier' => $tier,
            ':description' => $description,
            ':website_url' => $websiteUrl,
            ':logo_path' => $logoPath,
            ':sort_order' => $sortOrder,
        ]);
    }

    public function update(
        string $id,
        string $name,
        string $supporterType,
        string $tier,
        ?string $description,
        ?string $websiteUrl,
        ?string $logoPath,
        int $sortOrder
    ): bool {
        $stmt = $this->db->prepare(
            'UPDATE supporters
             SET name = :name,
                 supporter_type = :supporter_type,
                 tier = :tier,
                 description = :description,
                 website_url = :website_url,
                 logo_path = :logo_path,
                 sort_order = :sort_order
             WHERE id = :id'
        );

        return $stmt->execute([
            ':id' => $id,
            ':name' => $name,
            ':supporter_type' => $supporterType,
            ':tier' => $tier,
            ':description' => $description,
            ':website_url' => $websiteUrl,
            ':logo_path' => $logoPath,
            ':sort_order' => $sortOrder,
        ]);
    }

    public function delete(string $id): bool
    {
        $stmt = $this->db->prepare('DELETE FROM supporters WHERE id = :id');

        return $stmt->execute([':id' => $id]);
    }
}
