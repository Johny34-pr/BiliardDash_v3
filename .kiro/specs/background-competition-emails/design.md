# Design: versenyértesítők küldése a háttérben

## Overview

A versenyértesítők (versenykiírás, nevezés megnyílása) és a nevezési visszaigazolás jelenleg a webkérésen belül, címzettenként mennek ki. A javítás a küldést két lépésre bontja:

1. **Előjegyzés a kérésben.** A kérés csak adatbázissorokat ír egy új levélsorba (`mail_queue`), ez címzettenként néhány milliszekundum. Utána azonnal átirányít.
2. **Küldés a háttérben.** Egy percenként futó cron feladat (`tools/process-mail-queue.php`) adagokban kiküldi az előjegyzett leveleket, és a végén rögzíti az értesítés eredményét.

Döntések:

- **Adatbázis alapú sor, cron feldolgozóval.** Osztott tárhelyen az `exec()` és a háttérfolyamat-indítás jellemzően tiltott, a `fastcgi_finish_request()` pedig csak PHP-FPM alatt létezik. A cron viszont elérhető, és CLI-ben nincs futási időkorlát. Külső sorkezelő (Redis, RabbitMQ) osztott tárhelyen nem áll rendelkezésre.
- **Legfeljebb egyszeri küldés.** Ha a feldolgozó egy levél küldése közben áll le, nem tudható, kiment-e. Az ilyen „beragadt” sort sikertelennek jelöljük, nem küldjük újra. Ez a meglévő elvet követi: inkább maradjon ki valaki, mint hogy kétszer kapja meg.
- **A vezérlőpult többé nem küld.** Az esedékes nevezésindítási értesítést a cron feladat jegyzi elő minden futáskor. A vezérlőpult csak előjegyez (gyors), így cron hiányában sem marad ki az előjegyzés, de levelet a kérés nem küld.
- **Teljes kudarc után kézi újraküldés.** A korábbi `release()` (sor törlése) helyett az értesítés `failed` állapotba kerül a hiba okával. A szervező a listán újraindíthatja. Automatikus újrapróbálás nincs, hogy hibás SMTP beállítás mellett ne induljon percenként új körlevél-kísérlet.
- **A levél tartalma az előjegyzéskor készül el.** A sor a kész tárgyat és HTML-t tárolja. A címzett ugyanazt kapja, amit a régi kód küldött volna, és a feldolgozónak nem kell a versenyadatokat újra betöltenie.

## Glossary

- **Előjegyzés (enqueue):** levelek beírása a `mail_queue` táblába küldés nélkül.
- **Értesítés (notification):** a `competition_notifications` egy sora, egy (verseny, fajta) pár. Fajta: `announced` vagy `registration_open`.
- **Sorelem (queue item):** a `mail_queue` egy sora, egy címzettnek szóló egy levél.
- **Feldolgozó (worker):** a `tools/process-mail-queue.php` CLI szkript, amelyet a cron percenként futtat.
- **Adag (batch):** egy feldolgozói futás által legfeljebb kiküldött sorelemek száma (`MAIL_QUEUE_BATCH`, alapértelmezés 30), illetve időkerete (`MAIL_QUEUE_TIME_BUDGET`, alapértelmezés 45 másodperc).
- **Beragadt sorelem:** `sending` állapotú sorelem, amelynek zárolása 10 percnél régebbi.
- **Kérés útja (request path):** a `competitionStore`, `competitionNotify`, `dashboard`, és a nevezést rögzítő kérések.

## Bug Details

A levélküldés három szervezői belépési pontról indul, mindhárom szinkron:

| Belépési pont | Hívás | Fájl |
|---|---|---|
| Új verseny mentése, bejelölt értesítéssel | `NotificationService::notifyAnnounced()` | `AdminController::competitionStore()` |
| Kézi „értesítés kiküldése” gomb | `notifyAnnounced()` / `notifyRegistrationOpen()` | `AdminController::competitionNotify()` |
| Vezérlőpult betöltése | `sendDueRegistrationOpenNotices()` | `AdminController::dashboard()` |

Mindhárom a `NotificationService::dispatch()` metódusba fut, amely az `EmailService::sendToMany()` hívással címzettenként egy `EmailService::send()` hívást végez. A `send()` minden levélhez új PHPMailer példányt és új SMTP kapcsolatot nyit (kapcsolódás, TLS, hitelesítés), hiba esetén 3 kísérletet tesz `sleep(1)` szünetekkel, kísérletenként 15 másodperces időkorláttal.

A nevezési visszaigazolás (`CompetitionService::registerForCompetition()`, 5. lépés) ki van kommentelve, ezért jelenleg egyáltalán nem megy ki.

## Expected Behavior

- A kérés útja egyetlen `EmailService::send()` hívást sem végez. Előjegyez, majd átirányít vagy megjelenít (2.1–2.3, 2.9).
- A szervező visszajelzést kap: „Értesítés előjegyezve N tagnak, a küldés a háttérben folyik.” (2.5).
- A feldolgozó adagokban küld, megszakítás után folytatja, és egy sorelemet legfeljebb egyszer küld el (2.4, 2.6, 3.1).
- A versenylista értesítésenként mutatja az állapotot: előjegyezve (x / N kész), kiküldve (elküldött / sikertelen), sikertelen (ok és újraküldés gomb) (2.7, 2.8).
- Ha a legrégebbi függő sorelem 10 percnél régebbi, a lista figyelmeztet, hogy a háttérfeldolgozó valószínűleg nem fut (cron beállítás hiányzik).

## Hypothesized Root Cause

1. **Szinkron, címzettenkénti SMTP küldés a webkérésben.** N tag esetén a kérés ideje nagyjából N × (kapcsolódás + TLS + hitelesítés + küldés). Néhány tucat tagnál ez meghaladja a PHP `max_execution_time` értékét (XAMPP-on és a legtöbb osztott tárhelyen 30 s). Hibás vagy lassú kiszolgálónál a 3 × 15 s időkorlát és a `sleep(1)` ezt címzettenként sokszorozza.
2. **A futási időkorlát fatális hibát vált ki.** A „Maximum execution time exceeded” hiba nem kapható el `try/catch`-csel, ezért a `competitionNotify()` hibakezelése nem fut le, és a kérés HTTP 500-zal végződik (1.4). Az átirányítás és a visszajelzés elmarad.
3. **A félbeszakadt küldés lefoglalva marad.** A `claim()` a küldés előtt beszúrja az értesítés sorát, a `recordResult()` és a `release()` viszont a ciklus után futna. Megszakításkor a sor 0 darabszámokkal megmarad, a hátralévő tagok nem kapnak levelet, és az egyedi kulcs miatt újraküldeni sem lehet (1.6).
4. **A munkamenet és a kiszolgálói folyamat foglalt marad.** A PHP fájl alapú munkamenete a kérés végéig zárolva van, ezért a szervező minden további oldala várakozik. Osztott tárhelyen az egyidejű folyamatok száma korlátozott (entry process limit). A vezérlőpult minden betöltéskor újra elindíthatja a küldést, így egy újratöltés újabb hosszú kérést indít (1.5). Ez okozza, hogy a kiszolgáló „lehal”.

A javításhoz elég az 1. pontot megszüntetni: ha a kérés nem küld levelet, a 2–4. pont sem lép fel. A 3. pontot a sorelemenkénti állapot külön is kezeli.

## Correctness Properties

A tesztek PHPUnit 10 és Eris (`giorgiosironi/eris`) alatt, SQLite memóriabeli adatbázison futnak, tulajdonságonként legalább 100 iterációval (`$this->limitTo(100)`). Az `EmailService` helyett egy hamis küldő (`FakeMailer`) rögzíti a hívásokat, és címenként előre megadott sikert vagy hibát ad vissza.

### Property 1: A kérés útja nem küld, csak előjegyez

Bármely címzettlistára (ismétlődő címekkel is) és bármely kiváltó módra (`notifyAnnounced`, `notifyRegistrationOpen`, `enqueueDueRegistrationOpenNotices`) igaz, hogy a hívás után a küldő hívásainak száma 0, az értesítés állapota `queued`, és pontosan annyi sorelem jön létre, ahány egyedi cím van, címenként egy.

**Validates: Requirements 2.1, 2.2, 2.3, 2.5**

### Property 2: A feldolgozó minden sorelemet legfeljebb egyszer küld, és a sort kiüríti

Bármely sorméretre, adagméretre, címenkénti siker/hiba vektorra és megszakítási mintára (futás közben `sending` állapotban hagyott sorelemek, amelyek később beragadtnak minősülnek) igaz:
- egy futás legfeljebb adagméretnyi `send()` hívást végez;
- minden cím legfeljebb egyszer szerepel a küldő hívásai között;
- elég futás után minden sorelem végállapotban van (`sent` vagy `failed`);
- a hibás címek nem akadályozzák a többit: minden nem hibás, nem beragadt cím `sent` állapotú.

**Validates: Requirements 2.4, 2.6, 3.1, 3.4**

### Property 3: Az előjegyzés idempotens

Bármely (verseny, fajta) párra és bármely ismétlésszámra (1–5) igaz, hogy az előjegyzés ismételt hívása után egy értesítés és címzettenként egy sorelem létezik. Bármely nevezésre igaz, hogy a visszaigazolás ismételt előjegyzése után pontosan egy sorelem létezik.

**Validates: Requirements 2.10, 3.1, 3.2**

### Property 4: A lezárás a valós eredményt rögzíti

Bármely siker/hiba vektorra igaz, hogy az összes sorelem feldolgozása után az értesítés `recipient_count` értéke a `sent` sorelemek száma, `failed_count` értéke a `failed` sorelemek száma, és az állapot `sent`, ha legalább egy levél kiment, egyébként `failed` a legutóbbi hibaüzenettel. `failed` állapotú értesítés újra előjegyezhető, `sent` állapotú nem.

**Validates: Requirements 2.7, 2.8, 3.2**

### Property 5: A levél tartalma változatlan

Bármely versenyadatra (név, dátum, helyszín, határidők, nyitódátum vagy annak hiánya) igaz, hogy a sorelem tárgya és HTML-je megegyezik a régi `dispatch()` által küldött `subject` és `wrapHtml(subject, body)` értékével, és minden sorelem pontosan egy címzettet tartalmaz.

**Validates: Requirements 3.5**

### Property 6: Sikeres nevezés egy visszaigazolást jegyez elő, elutasított egyet sem

Bármely nevezőadatra igaz, hogy sikeres `registerForCompetition()` / `registerSelf()` / `registerAsAdmin()` után pontosan egy visszaigazoló sorelem létezik a nevező címére, a küldő hívásainak száma 0. Elutasított nevezésnél (még nem nyílt meg, lejárt határidő, ismétlődő cím) nem jön létre sorelem.

**Validates: Requirements 2.9, 3.11**

## Fix Implementation

### Architektúra

```mermaid
flowchart LR
    subgraph Webkérés
        A[competitionStore / competitionNotify] --> N[NotificationService::enqueue*]
        D[dashboard] --> N
        R[registerForCompetition] --> C[MailQueueService::enqueueOne]
        N --> Q[(mail_queue)]
        C --> Q
        N --> CN[(competition_notifications<br/>status = queued)]
    end
    subgraph Cron, percenként
        W[tools/process-mail-queue.php] --> E[NotificationService::enqueueDue...]
        W --> P[MailQueueService::processBatch]
        P --> Q
        P --> S[EmailService::send]
        P --> F[finalize: competition_notifications<br/>status = sent / failed]
    end
```

### Adatmodell: `database/migrations/016_add_mail_queue.sql`

```sql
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
    locked_at DATETIME DEFAULT NULL,
    sent_at DATETIME DEFAULT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uk_mail_queue_dedupe (dedupe_key),
    INDEX idx_mail_queue_status (status, created_at),
    INDEX idx_mail_queue_notification (notification_id, status),
    CONSTRAINT fk_mail_queue_notification
        FOREIGN KEY (notification_id) REFERENCES competition_notifications(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE competition_notifications
    -- queued | sent | failed. A meglévő sorok már kimentek.
    ADD COLUMN status VARCHAR(10) NOT NULL DEFAULT 'sent' AFTER kind,
    ADD COLUMN queued_count INT UNSIGNED NOT NULL DEFAULT 0 AFTER status,
    ADD COLUMN last_error TEXT DEFAULT NULL AFTER failed_count;
```

A `tests/TestCase.php` SQLite sémája ugyanezeket az oszlopokat és a `mail_queue` táblát kapja. Az új kód az időbélyegeket PHP-ból adja át paraméterként (`date('Y-m-d H:i:s')`), nem `NOW()`-val, hogy SQLite-on is fusson.

### Komponensek és interfészek

**`App\Models\MailQueue`** (új): SQL műveletek a `mail_queue` táblán.
- `insertIgnoreDuplicate(array $row): bool` — ütközésnél (23000) `false`.
- `claimNext(int $limit, string $now): array` — `pending` sorok kiválasztása `created_at` szerint, majd soronként `UPDATE ... SET status='sending', locked_at=:now WHERE id=:id AND status='pending'`. Csak az 1 érintett sorú elemeket adja vissza, így két párhuzamos feldolgozó sem kapja meg ugyanazt.
- `markSent(string $id, string $now)`, `markFailed(string $id, string $error)`.
- `failStale(string $olderThan): array` — beragadt `sending` sorok `failed` állapotba, „A küldés kimenetele ismeretlen (a feldolgozó megszakadt)” üzenettel. Visszaadja az érintett `notification_id`-kat.
- `countByStatus(string $notificationId): array`, `oldestPendingCreatedAt(): ?string`, `progressByNotifications(array $ids): array`.

**`App\Services\MailQueueService`** (új):
- `enqueueOne(string $dedupeKey, string $to, string $subject, string $html, ?string $notificationId = null): bool`
- `enqueueMany(string $notificationId, array $recipients, string $subject, string $html): int` — tranzakcióban, egyedi címekre; az előjegyzett darabszámot adja vissza.
- `processBatch(int $limit, int $timeBudgetSeconds): array{sent:int, failed:int, stale:int}` — először `failStale()`, aztán `claimNext()`, soronként `EmailService::send()`, majd `markSent`/`markFailed` a `getLastError()` szövegével. Az időkeret lejártakor nem vesz fel új sorelemet (a már zároltakat `pending`-re visszaállítja). Végül minden érintett értesítésre meghívja a `NotificationService::finalize()` metódust.
- Az `EmailService` interfésze nem változik; a feldolgozó a meglévő `send()`-et hívja, így az átvitel (`smtp`/`mail`/`log`), az újrapróbálás és a hibaüzenetek változatlanok (3.9).

**`App\Models\CompetitionNotification`** (módosul):
- `claim(string $competitionId, string $kind): ?string` — beszúrás `status='queued'` értékkel; ütközésnél `UPDATE ... SET status='queued', last_error=NULL, sent_at=NULL WHERE competition_id=? AND kind=? AND status='failed'`, és ha ez 1 sort érint, a régi sorelemeket törli, és a meglévő azonosítót adja vissza. Egyébként `null`.
- `markQueued(string $id, int $count)`, `finalize(string $id, int $sent, int $failed, ?string $error, string $now)`.
- `findByCompetition()` és `findKindsByCompetitions()` az állapotot és a darabszámokat is visszaadja.
- `findDueForRegistrationOpen()` változatlan: bármilyen állapotú meglévő sor kizárja a versenyt (3.6).
- `release()` megmarad a „nincs címzett” utólagos esetre.

**`App\Services\NotificationService`** (módosul):
- `notifyAnnounced()` és `notifyRegistrationOpen()` a `dispatch()` helyett `enqueue()`-t hív. Eredmény: `array{queued:int, skipped:bool, reason:?string}`.
- `enqueue()`: címzettek lekérése; üres lista esetén `skipped` (3.3); `claim()`; a tárgy és a `wrapHtml(subject, body)` egyszeri előállítása; `MailQueueService::enqueueMany()`; `markQueued()`.
- `sendDueRegistrationOpenNotices()` átnevezve `enqueueDueRegistrationOpenNotices()`-re, ugyanazzal a kimenettel, de `queued` darabszámmal.
- `finalize(string $notificationId)`: ha nincs `pending`/`sending` sorelem, a darabszámokból `sent` vagy `failed` állapotot rögzít (Property 4).
- `getStatus()` / `getSentKinds()` helyett `getStatuses(array $competitionIds)`: verseny → fajta → `{status, queued, sent, failed, last_error}`.
- A törzsépítő metódusok (`buildAnnouncedBody`, `buildRegistrationOpenBody`) változatlanok.

**`App\Services\EmailService`** (kis módosítás):
- Új `buildRegistrationConfirmation(array $data): array{subject:string, html:string}`, amely a meglévő tárgyat és a privát `buildHtmlBody()` eredményét adja vissza. A `sendRegistrationConfirmation()` erre épül, viselkedése változatlan.

**`App\Services\CompetitionService`** (módosul):
- A konstruktor aláírása marad (`PDO`, `EmailService`); belül `MailQueueService`-t hoz létre ugyanazzal a kapcsolattal.
- `registerForCompetition()` 5. lépése: `enqueueOne('r:' . $registrationId, ...)` egy `try/catch (\Throwable)` blokkban. Hiba esetén csak naplóz, a nevezés érvényes marad (3.10). A szabályellenőrzések (1–2. lépés) a mentés előtt dobnak, ezért elutasított nevezés nem jegyez elő (3.11).

**`App\Controllers\AdminController`** (módosul):
- `competitionStore()`, `competitionNotify()`: az új eredmény alapján `describeNotification()` szöveg: „Értesítés előjegyezve N tagnak. A levelek a háttérben, néhány percen belül mennek ki.” Kihagyásnál a korábbi hibaüzenet.
- `dashboard()`: `enqueueDueRegistrationOpenNotices()`; a flash üzenet „Előjegyeztük a nevezésindítási értesítést: …”.
- `competitionList()`: `getStatuses()` és `MailQueueService::oldestPendingCreatedAt()` átadása a nézetnek.

**`src/Views/admin/competitions/index.php`** (módosul): értesítésenként jelvény: „Előjegyezve (x/N)”, „Kiküldve (N, k sikertelen)”, „Sikertelen” a hiba okával és az újraküldés gombbal. Figyelmeztető sáv, ha a legrégebbi függő sorelem 10 percnél régebbi.

**`tools/process-mail-queue.php`** (új CLI szkript):
1. Kizárólag CLI-ből fut (`PHP_SAPI === 'cli'`), különben kilép.
2. Nem blokkoló `flock` a `storage/locks/mail-queue.lock` fájlon; ha egy előző futás még tart, kilép (nincs átfedés).
3. `NotificationService::enqueueDueRegistrationOpenNotices()`.
4. `MailQueueService::processBatch(MAIL_QUEUE_BATCH, MAIL_QUEUE_TIME_BUDGET)`.
5. Rövid összegzés a standard kimenetre; kilépési kód 0, vagy 1 ha volt sikertelen levél.

**`tools/send-notifications.php`**: a `--check` mód változatlan (3.7); küldési módban a `process-mail-queue.php` logikáját hívja (előjegyzés + egy adag), hogy a meglévő cron bejegyzések is működjenek.

**`config/mail.php`**: `queue_batch` (`MAIL_QUEUE_BATCH`, 30) és `queue_time_budget` (`MAIL_QUEUE_TIME_BUDGET`, 45). `.env.example` és README: a cron bejegyzés percenkénti futtatásra:

```cron
* * * * * /usr/bin/php /home/<fiók>/okanyibiliard/tools/process-mail-queue.php >> /home/<fiók>/logs/mail-queue.log 2>&1
```

### Hibakezelés

| Helyzet | Viselkedés |
|---|---|
| Nincs regisztrált tag | `skipped`, foglalás nélkül, hibaüzenet a szervezőnek (3.3) |
| Az értesítés már előjegyezve vagy kiküldve | `skipped`, „Ez az értesítés már elő van jegyezve vagy kiment.” |
| Az előjegyzés adatbázishibája | A tranzakció visszagördül, a foglalás törlődik, a szervező hibaüzenetet kap; a kérés nem 500-zal végződik |
| Egy cím küldése sikertelen | A sorelem `failed` a `getLastError()` szövegével; a többi folytatódik (3.4) |
| A feldolgozó megszakad küldés közben | 10 perc után a beragadt sorelem `failed` „ismeretlen kimenetel” okkal; újra nem küldjük (3.1) |
| Átfedő cron futások | A `flock` miatt a második kilép; a `claimNext()` feltételes UPDATE-je enélkül is kizárja a kettős küldést |
| Minden levél sikertelen | Az értesítés `failed`, a lista mutatja az okot és az újraküldés gombot (2.8) |
| A visszaigazolás előjegyzése sikertelen | Naplózás, a nevezés érvényes (3.10) |
| Nem fut a cron | A lista 10 perc után figyelmeztet |

## Testing Strategy

**Felderítő teszt (a javítatlan kódon bukik):** `tests/Unit/NotificationRequestPathTest.php`. `FakeMailer`-rel és 40 taggal meghívja a `notifyAnnounced()`-ot, és elvárja, hogy a küldő hívásainak száma 0 legyen. A javítatlan kódon 40 hívás történik, ez igazolja, hogy a kérés útja címzettenként küld (1.1–1.4 gyökéroka). Ugyanez a `notifyRegistrationOpen()` és a `sendDueRegistrationOpenNotices()` hívásokra.

**Megőrzési tesztek (a javítatlan kódon is átmennek):** a javítás előtt megírva rögzítik a jelenlegi viselkedést:
- Property 5 referencia-összevetéssel: a javítatlan kódon a küldő által kapott tárgy és HTML, a javított kódon a sorelem tárgya és HTML-je ugyanaz a várt érték.
- Kétszeres indítás egy értesítést és címzettenként egy levelet eredményez (3.1).
- Nincs tag → kihagyás (3.3); hibás cím mellett a többiek megkapják (3.4); esedékesség szabályai (3.6).

**Javítás-ellenőrző tulajdonságtesztek:** `tests/Properties/MailQueuePropertiesTest.php`, Property 1–6, egy teszt tulajdonságonként, legalább 100 iterációval.

**Példa- és peremtesztek:**
- `describeNotification()` szövegei előjegyzett, kihagyott és sikertelen esetre (2.5).
- `getStatuses()` adatszerkezete a listanézethez (2.7).
- A visszaigazolás előjegyzésének kivétele mellett a nevezés megmarad (3.10).
- Az időkeret lejártakor a zárolt, de el nem küldött sorelem `pending`-re kerül vissza.

**Integrációs teszt:** `log` átvitellel a feldolgozó a `storage/logs/mail.log`-ba írja a leveleket, az eredeti tárggyal és címzettel (3.9).

**Kézi füstteszt az éles tárhelyen:** a migráció futtatása, a cron bejegyzés beállítása, majd új verseny mentése bejelölt értesítéssel. Elvárt: az átirányítás 1 másodpercen belül megtörténik, más oldalak közben is betöltenek, a lista „Előjegyezve” állapotot mutat, majd néhány perc múlva „Kiküldve”-t. A `php tools/send-notifications.php --check` levél nélkül fut le (3.7). A jelszó-visszaállító levél továbbra is azonnal kimegy (3.8).

A `tests/TestCase.php` `createCompetitionService()` mockja kiegészül a `buildRegistrationConfirmation()` metódussal, mert a nevezés mostantól hívja.
