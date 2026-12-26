# Implementation Plan

## Overview

A versenyértesítők és a nevezési visszaigazolás küldése a webkérésből egy adatbázis alapú levélsorba (`mail_queue`) kerül át, amelyet egy percenként futó cron feldolgozó (`tools/process-mail-queue.php`) küld ki adagokban. A sorrend: felderítő teszt a javítatlan kódon, megőrzési tesztek, a javítás, végül regressziós és integrációs ellenőrzés.

## Tasks

- [x] 1. Felderítő teszt: a kérés útja címzettenként küld
  - [x] 1.1 Hamis küldő a tesztekhez
    - `tests/Support/FakeMailer.php`: az `EmailService` leszármazottja, amely felülírja a `send()`-et, rögzíti a hívásokat (címzett, tárgy, HTML), és címenként előre megadott sikert vagy hibát ad vissza, a `getLastError()` értékével együtt
    - _Requirements: 1.1, 1.2, 1.3_
  - [x] 1.2 Felderítő teszt írása és futtatása a javítatlan kódon
    - `tests/Unit/NotificationRequestPathTest.php`: 40 tag mellett a `notifyAnnounced()`, a `notifyRegistrationOpen()` és a `sendDueRegistrationOpenNotices()` hívása után a küldő hívásainak száma 0
    - Az SQLite-hoz `NOW()` függvény regisztrálása (`sqliteCreateFunction`), ahogy a `CompetitionPropertiesTest` teszi
    - A teszt a javítatlan kódon BUKIK (40 hívás); a bukás rögzíti a gyökérokot
    - _Requirements: 1.1, 1.2, 1.3, 1.4, 2.1, 2.2, 2.3_

- [x] 2. Megőrzési tesztek a javítatlan kódon
  - [x] 2.1 Megőrzési példatesztek
    - `tests/Unit/NotificationPreservationTest.php`: kétszeres indítás egy értesítést és címzettenként egy levelet ad (3.1); részleges siker után nincs teljes újraküldés (3.2); nincs tag → kihagyás és üzenet (3.3); hibás cím mellett a többiek megkapják (3.4); esedékesség: még nem nyílt meg / nyitott / lejárt / már kiment (3.6)
    - Az ellenőrzések a küldő hívásait vagy (a javítás után) a sorelemeket nézik egy közös segédmetóduson át, hogy a javítás után is futtathatók maradjanak
    - Futtatás: a javítatlan kódon ÁTMEGY
    - _Requirements: 3.1, 3.2, 3.3, 3.4, 3.6_
  - [x] 2.2 Property test: a levél tartalma változatlan
    - **Property 5: A levél tartalma változatlan**
    - Eris generátorok a versenyadatokra (név ékezetekkel és HTML-különlegességekkel, dátum, helyszín, határidő, nyitódátum vagy null); a várt tárgy és `wrapHtml(subject, body)` összevetése a ténylegesen küldött / előjegyzett értékkel; címzettenként egy levél; `limitTo(100)`
    - Futtatás: a javítatlan kódon ÁTMEGY
    - **Validates: Requirements 3.5**

- [x] 3. Checkpoint: a felderítő teszt bukik, a megőrzési tesztek átmennek
  - `vendor/bin/phpunit tests/Unit/NotificationRequestPathTest.php tests/Unit/NotificationPreservationTest.php`; ha a viselkedés eltér a várttól, egyeztetés a felhasználóval

- [x] 4. Adatbázis séma
  - [x] 4.1 Migráció
    - `database/migrations/016_add_mail_queue.sql`: `mail_queue` tábla (`dedupe_key` egyedi kulcs, státusz- és értesítésindex, kaszkád törlés), a `competition_notifications` új oszlopai: `status` (alapértelmezés `sent`), `queued_count`, `last_error`
    - _Requirements: 2.4, 2.6, 2.7, 2.8_
  - [x] 4.2 Teszt séma
    - `tests/TestCase.php`: SQLite-kompatibilis `mail_queue` tábla és az új oszlopok
    - _Requirements: 2.4, 2.7_

- [x] 5. Levélsor réteg
  - [x] 5.1 `App\Models\MailQueue`
    - `insertIgnoreDuplicate()`, `claimNext()` feltételes `UPDATE ... WHERE status='pending'` zárolással, `markSent()`, `markFailed()`, `releaseToPending()`, `failStale()`, `countByStatus()`, `oldestPendingCreatedAt()`, `progressByNotifications()`; időbélyegek PHP-ból paraméterként
    - _Requirements: 2.4, 2.6, 2.10, 3.1_
  - [x] 5.2 `App\Services\MailQueueService`
    - `enqueueOne()`, `enqueueMany()` tranzakcióban egyedi címekre, `processBatch(limit, timeBudget)`: beragadt sorok lezárása, zárolás, küldés az `EmailService::send()`-del, eredmény rögzítése a `getLastError()` szövegével, időkeret lejártakor a maradék visszaállítása `pending`-re, végül az érintett értesítések lezárása
    - _Requirements: 2.4, 2.6, 3.1, 3.4, 3.9_
  - [x] 5.3 Property test: a feldolgozó legfeljebb egyszer küld, és kiüríti a sort
    - **Property 2: A feldolgozó minden sorelemet legfeljebb egyszer küld, és a sort kiüríti**
    - Generátorok: sorméret (0–60), adagméret (1–25), címenkénti siker/hiba vektor, megszakítási minta (sorelemek `sending` állapotban, régi `locked_at`-tel); ellenőrzés: futásonként legfeljebb adagméretnyi hívás, címenként legfeljebb egy hívás, elég futás után minden sorelem végállapotú, minden nem hibás és nem beragadt cím `sent`; `limitTo(100)`
    - **Validates: Requirements 2.4, 2.6, 3.1, 3.4**
  - [x] 5.4 Példatesztek a levélsorhoz
    - Időkeret lejártakor a zárolt, el nem küldött sorelem visszakerül `pending`-be; két egymás utáni `claimNext()` nem ad vissza közös elemet
    - _Requirements: 2.4, 2.6_

- [x] 6. Értesítések előjegyzése
  - [x] 6.1 `CompetitionNotification` bővítése
    - `claim(competitionId, kind): ?string` `queued` állapottal, `failed` sor újrafoglalása a régi sorelemek törlésével; `markQueued()`, `finalize()`; a lekérdezések az állapotot és a darabszámokat is visszaadják; `findDueForRegistrationOpen()` változatlan
    - _Requirements: 2.7, 2.8, 3.1, 3.2, 3.6_
  - [x] 6.2 `NotificationService` átállítása előjegyzésre
    - `dispatch()` helyett `enqueue()`: címzettek, kihagyás üres listánál, foglalás, tárgy és `wrapHtml()` egyszeri előállítása, `enqueueMany()`, `markQueued()`; adatbázishibánál a foglalás törlése és hibás eredmény; eredmény: `{queued, skipped, reason}`
    - `sendDueRegistrationOpenNotices()` → `enqueueDueRegistrationOpenNotices()`; új `finalize(notificationId)` és `getStatuses(competitionIds)`
    - _Requirements: 2.1, 2.2, 2.3, 2.5, 2.8, 3.2, 3.3, 3.5_
  - [x] 6.3 Property test: a kérés útja nem küld, csak előjegyez
    - **Property 1: A kérés útja nem küld, csak előjegyez**
    - Generátorok: címzettlista ismétlődő címekkel (1–50), kiváltó mód (`notifyAnnounced` / `notifyRegistrationOpen` / `enqueueDueRegistrationOpenNotices`); ellenőrzés: 0 küldési hívás, `queued` állapot, egyedi címenként egy sorelem; `limitTo(100)`
    - **Validates: Requirements 2.1, 2.2, 2.3, 2.5**
  - [x] 6.4 Property test: az előjegyzés idempotens
    - **Property 3: Az előjegyzés idempotens**
    - Generátorok: fajta, ismétlésszám (1–5), címzettlista; ugyanígy a visszaigazolás ismételt `enqueueOne('r:{id}')` hívása; ellenőrzés: egy értesítés, címzettenként egy sorelem, nevezésenként egy visszaigazolás; `limitTo(100)`
    - **Validates: Requirements 2.10, 3.1, 3.2**
  - [x] 6.5 Property test: a lezárás a valós eredményt rögzíti
    - **Property 4: A lezárás a valós eredményt rögzíti**
    - Generátor: siker/hiba vektor; feldolgozás után `recipient_count` = `sent` sorelemek, `failed_count` = `failed` sorelemek, állapot `sent` ha legalább egy kiment, különben `failed` hibaüzenettel; `failed` újra előjegyezhető, `sent` nem; `limitTo(100)`
    - **Validates: Requirements 2.7, 2.8, 3.2**

- [x] 7. Nevezési visszaigazolás visszakapcsolása
  - [x] 7.1 `EmailService::buildRegistrationConfirmation()`
    - A meglévő tárgy és `buildHtmlBody()` visszaadása; a `sendRegistrationConfirmation()` erre épül, viselkedése változatlan
    - _Requirements: 2.9, 3.5_
  - [x] 7.2 `CompetitionService::registerForCompetition()` 5. lépése
    - A kommentelt hívás helyett `MailQueueService::enqueueOne('r:' . $registrationId, ...)` `try/catch (\Throwable)` blokkban, hiba esetén naplózás; a konstruktor aláírása marad
    - `tests/TestCase.php` `createCompetitionService()` mockja kiegészül a `buildRegistrationConfirmation()` metódussal
    - _Requirements: 2.9, 2.10, 3.10, 3.11_
  - [x] 7.3 Property test: sikeres nevezés egy visszaigazolást jegyez elő, elutasított egyet sem
    - **Property 6: Sikeres nevezés egy visszaigazolást jegyez elő, elutasított egyet sem**
    - Generátorok: nevezőadatok (név, cím, telefon), belépési pont (`registerForCompetition` / `registerSelf` / `registerAsAdmin`), elutasítási ok (nincs / még nem nyílt meg / lejárt / ismétlődő); ellenőrzés: sikernél pontosan egy sorelem a nevező címére és 0 küldési hívás, elutasításnál 0 sorelem; `limitTo(100)`
    - **Validates: Requirements 2.9, 3.11**
  - [x] 7.4 Példateszt: az előjegyzés hibája nem vonja vissza a nevezést
    - Hibát dobó levélsor mellett a nevezés rögzítve marad, a nevezőszám nő
    - _Requirements: 3.10_

- [x] 8. Szervezői felület
  - [x] 8.1 `AdminController` átállítása
    - `competitionStore()`, `competitionNotify()`: `describeNotification()` az új eredményre („Értesítés előjegyezve N tagnak…”, kihagyás, hiba); `dashboard()`: `enqueueDueRegistrationOpenNotices()` és az új flash szöveg; `competitionList()`: `getStatuses()` és `oldestPendingCreatedAt()` a nézetnek
    - _Requirements: 2.1, 2.2, 2.3, 2.5_
  - [x] 8.2 Versenylista nézet
    - `src/Views/admin/competitions/index.php`: állapotjelvények (Előjegyezve x/N, Kiküldve N / k sikertelen, Sikertelen okkal és újraküldés gombbal); figyelmeztető sáv, ha a legrégebbi függő sorelem 10 percnél régebbi
    - _Requirements: 2.7, 2.8_
  - [x] 8.3 Példatesztek a visszajelzéshez
    - `describeNotification()` szövegei előjegyzett, kihagyott és sikertelen esetre; `getStatuses()` szerkezete
    - _Requirements: 2.5, 2.7_

- [x] 9. Háttérfeldolgozó és beállítások
  - [x] 9.1 `tools/process-mail-queue.php`
    - Csak CLI; nem blokkoló `flock` a `storage/locks/mail-queue.lock` fájlon; esedékes értesítések előjegyzése; `processBatch()` a beállított adaggal és időkerettel; összegzés és kilépési kód
    - _Requirements: 2.3, 2.4, 2.6, 3.1_
  - [x] 9.2 `tools/send-notifications.php` igazítása
    - `--check` mód változatlan; küldési módban az előjegyzés és egy adag feldolgozása a `process-mail-queue.php` logikájával
    - _Requirements: 3.7_
  - [x] 9.3 Beállítások és dokumentáció
    - `config/mail.php`: `queue_batch` (`MAIL_QUEUE_BATCH`, 30), `queue_time_budget` (`MAIL_QUEUE_TIME_BUDGET`, 45); `.env.example`; README: migráció, percenkénti cron bejegyzés osztott tárhelyre, a vezérlőpult többé nem küld
    - _Requirements: 2.4_

- [x] 10. Regressziós és integrációs ellenőrzés
  - [x] 10.1 A felderítő teszt most átmegy
    - A 1.2-es teszt az új API-ra igazítva (`enqueueDueRegistrationOpenNotices`) ÁTMEGY
    - _Requirements: 2.1, 2.2, 2.3_
  - [x] 10.2 A megőrzési tesztek továbbra is átmennek
    - 2.1 és 2.2 újrafuttatása a javított kódon
    - _Requirements: 3.1, 3.2, 3.3, 3.4, 3.5, 3.6_
  - [x] 10.3 Integrációs teszt `log` átvitellel
    - `tests/Integration/MailQueueLogTransportTest.php`: előjegyzés, majd `processBatch()` ideiglenes `log_path`-ra; a naplóban a várt címzettek és tárgyak szerepelnek, az értesítés `sent`
    - _Requirements: 3.9_
  - [x] 10.4 Teljes tesztkészlet
    - `vendor/bin/phpunit`; minden meglévő teszt átmegy

- [x] 11. Checkpoint: kézi füstteszt
  - Migráció (`php tools/migrate.php`), `php tools/process-mail-queue.php` kézi futtatása `log` átvitellel, új verseny mentése bejelölt értesítéssel: az átirányítás azonnali, a lista „Előjegyezve”, majd a feldolgozó után „Kiküldve”; `php tools/send-notifications.php --check` levél nélkül fut; a jelszó-visszaállító levél továbbra is azonnal kimegy (3.8). Kérdés esetén egyeztetés a felhasználóval
  - _Requirements: 1.5, 2.4, 3.7, 3.8_

## Notes

- A `*`-gal jelölt feladatok elhagyhatók, ha gyorsabb javítás kell.
- Az éles tárhelyen a cron bejegyzést kézzel kell beállítani a tárhely kezelőfelületén (percenkénti futás). Enélkül a levelek előjegyezve maradnak, és a versenylista 10 perc után figyelmeztet.
- A migráció a meglévő `competition_notifications` sorokat `sent` állapotúnak veszi, így a korábban kiküldött értesítések nem indulnak újra.
- A félbeszakadt küldésű levelet a feldolgozó nem küldi újra (legfeljebb egyszeri kézbesítés); ezek „ismeretlen kimenetel” okkal sikertelenként jelennek meg.
