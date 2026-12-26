-- ============================================================================
-- Okányi Biliárd Klub weboldal - Levélsor a háttérben küldéshez
-- Migráció: 016_add_mail_queue.sql
--
-- Leírás:
--   A versenyértesítők és a nevezési visszaigazolás eddig a webkérésen belül,
--   címzettenként mentek ki. Sok tagnál ez túllépte a PHP futási időkorlátját,
--   a kérés 500-zal végződött, és a félbeszakadt kiküldés lefoglalva maradt.
--   Mostantól a kérés csak előjegyzi a leveleket ebbe a sorba, a kiküldést a
--   percenként futó tools/process-mail-queue.php végzi adagokban.
--
--   1. mail_queue: egy sor egy címzettnek szóló egy levél, a kész tárggyal és
--      HTML-lel. A dedupe_key egyedi kulcsa akadályozza meg, hogy ugyanaz a
--      levél kétszer kerüljön a sorba. A sorelem legfeljebb egyszer megy ki:
--      a megszakadt (beragadt) küldést a feldolgozó sikertelennek jelöli,
--      nem küldi újra.
--
--   2. competition_notifications új oszlopai: az értesítés állapota
--      (előjegyezve / kiküldve / sikertelen), az előjegyzett levelek száma és
--      teljes kudarc esetén a hiba oka. A meglévő sorok már kimentek, ezért
--      az állapot alapértéke 'sent'.
-- ============================================================================

-- ---------------------------------------------------------------------------
-- 1. Levélsor
-- ---------------------------------------------------------------------------
CREATE TABLE mail_queue (
    id CHAR(36) PRIMARY KEY,

    -- Az értesítés, amelyhez a levél tartozik; visszaigazolásnál NULL
    notification_id CHAR(36) DEFAULT NULL,

    -- Kétszeres előjegyzés elleni kulcs:
    --   körlevél:       'n:{notification_id}:{email}'
    --   visszaigazolás: 'r:{registration_id}'
    dedupe_key VARCHAR(191) NOT NULL,

    recipient VARCHAR(255) NOT NULL,
    subject VARCHAR(255) NOT NULL,
    html MEDIUMTEXT NOT NULL,

    -- pending | sending | sent | failed
    status VARCHAR(10) NOT NULL DEFAULT 'pending',
    last_error TEXT DEFAULT NULL,

    -- A feldolgozó a küldés előtt zárolja a sort. A 10 percnél régebbi
    -- zárolású 'sending' sor beragadtnak minősül.
    locked_at DATETIME DEFAULT NULL,
    sent_at DATETIME DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,

    UNIQUE KEY uk_mail_queue_dedupe (dedupe_key),
    INDEX idx_mail_queue_status (status, created_at),
    INDEX idx_mail_queue_notification (notification_id, status),

    -- Az értesítés (vagy a versenye) törlésekor a hozzá tartozó levelek is
    -- törlődnek
    CONSTRAINT fk_mail_queue_notification
        FOREIGN KEY (notification_id) REFERENCES competition_notifications(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 2. Az értesítések állapota
-- ---------------------------------------------------------------------------
ALTER TABLE competition_notifications
    -- queued | sent | failed. A meglévő sorok már kimentek.
    ADD COLUMN status VARCHAR(10) NOT NULL DEFAULT 'sent' AFTER kind,
    ADD COLUMN queued_count INT UNSIGNED NOT NULL DEFAULT 0 AFTER status,
    ADD COLUMN last_error TEXT DEFAULT NULL AFTER failed_count;
