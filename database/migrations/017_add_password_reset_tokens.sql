-- ============================================================================
-- Okányi Biliárd Klub weboldal - Elfelejtett jelszó e-mailben
-- Migráció: 017_add_password_reset_tokens.sql
--
-- Leírás:
--   A tag a belépő oldalról maga kérhet új jelszót: a rendszer egy
--   egyszer használható, 60 percig érvényes hivatkozást küld a fiók e-mail
--   címére, amelyen új jelszót állíthat be. Eddig erre csak a szervezői
--   visszaállítás volt mód.
--
--   password_reset_tokens: a kiküldött hivatkozások tokenjei.
--
--      A token maga csak a levélben szerepel. Az adatbázis a SHA-256
--      lenyomatát tárolja, így egy kiszivárgott adatbázisból nem lehet
--      jelszót visszaállítani. A token 256 bites véletlen érték, ezért a
--      lenyomat szerinti, indexelt keresés nem ad felületet időzítéses
--      támadásra.
--
--      Egy fiókhoz egyszerre több élő token is tartozhat (ha a tag többször
--      kért levelet, bármelyik működik). Sikeres jelszócserénél a fiók
--      összes tokenje törlődik.
--
--      A created_at és az expires_at értékét az alkalmazás írja, nem a
--      NOW(): így a PHP és a MySQL időzónájának eltérése nem rövidíti meg
--      és nem nyújtja meg a hivatkozás élettartamát.
-- ============================================================================

CREATE TABLE password_reset_tokens (
    id CHAR(36) PRIMARY KEY,
    user_id CHAR(36) NOT NULL,

    -- A levélben küldött token SHA-256 lenyomata (64 hex karakter)
    token_hash CHAR(64) NOT NULL,

    expires_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL,

    UNIQUE KEY uk_password_reset_token (token_hash),
    INDEX idx_password_reset_user (user_id, created_at),
    INDEX idx_password_reset_expires (expires_at),

    -- A fiók törlésével a tokenjei is megszűnnek
    CONSTRAINT fk_password_reset_user
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
