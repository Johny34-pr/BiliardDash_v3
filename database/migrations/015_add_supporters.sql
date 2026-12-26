-- ============================================================================
-- Okányi Biliárd Klub weboldal - Támogatók
-- Migráció: 015_add_supporters.sql
--
-- Leírás:
--   A klub támogatóinak (cégek, szervezetek és magánszemélyek) nyilvántartása.
--   A Támogatók modul a Beállítások oldalon ki- és bekapcsolható
--   (supporters_enabled), alapértelmezetten bekapcsolva.
--
--   Oszlopok:
--     name            a cég, szervezet vagy magánszemély megjelenő neve
--     supporter_type  'company' (cég / szervezet) vagy 'individual' (magánszemély)
--     tier            támogatási fokozat: 'main' (Főtámogató),
--                     'featured' (Kiemelt támogató), 'supporter' (Támogató)
--     description     rövid bemutatás vagy köszönő megjegyzés (opcionális)
--     website_url     a támogató honlapja (csak http/https séma, opcionális)
--     logo_path       feltöltött logó elérési útja a public/ alatt (opcionális)
--     sort_order      sorrendszám egy fokozaton belül (kisebb szám elöl)
-- ============================================================================

CREATE TABLE IF NOT EXISTS supporters (
    id CHAR(36) PRIMARY KEY,
    name VARCHAR(160) NOT NULL,
    supporter_type VARCHAR(20) NOT NULL DEFAULT 'company',
    tier VARCHAR(20) NOT NULL DEFAULT 'supporter',
    description TEXT NULL,
    website_url VARCHAR(500) NULL,
    logo_path VARCHAR(500) NULL,
    sort_order INT NOT NULL DEFAULT 0,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    INDEX idx_supporter_type (supporter_type),
    INDEX idx_supporter_tier_order (tier, sort_order, name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A Támogatók modul kapcsolója: alapértelmezetten aktív, a Beállítások
-- felületen bármikor kikapcsolható.
INSERT IGNORE INTO site_settings (setting_key, setting_value) VALUES
('supporters_enabled', '1');
