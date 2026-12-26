<?php

declare(strict_types=1);

namespace Tests\Properties;

use App\Core\AppException;
use App\Models\CompetitionNotification;
use App\Models\MailQueue;
use App\Services\CompetitionService;
use App\Services\MailQueueService;
use App\Services\NotificationService;
use Eris\Generators;
use Eris\TestTrait;
use Tests\Support\FakeMailer;
use Tests\TestCase;

/**
 * A levélsor és a háttérbeli kiküldés tulajdonságtesztjei.
 *
 * A feldolgozó a valódi MailQueueService, SQLite memóriabeli adatbázison; a
 * küldő a FakeMailer, amely címenként előre megadott sikert vagy hibát ad.
 * Az óra rögzített, így az időkeret soha nem jár le, és a beragadtság
 * kizárólag a zárolás időbélyegén múlik.
 */
class MailQueuePropertiesTest extends TestCase
{
    use TestTrait;

    /** A generált sor legnagyobb mérete */
    private const MAX_QUEUE_SIZE = 60;

    /** A generált címzettlista legnagyobb mérete (Property 1) */
    private const MAX_RECIPIENTS = 50;

    /**
     * Az alapcímek száma (Property 1). Kisebb a lista méreténél, így a
     * generált listában gyakran ugyanaz a cím több változatban is szerepel.
     */
    private const BASE_ADDRESS_COUNT = 20;

    /** Rögzített tesztóra: 2026-01-01 12:00:00 helyi idő szerint */
    private float $now = 0.0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->now = (float) strtotime('2026-01-01 12:00:00');

        // A CompetitionNotification::findDueForRegistrationOpen() MySQL NOW()-t
        // használ, ezt az SQLite-on PHP függvénnyel pótoljuk.
        $this->db->sqliteCreateFunction('NOW', static fn (): string => date('Y-m-d H:i:s'));
    }

    /**
     * Property 1: A kérés útja nem küld, csak előjegyez
     *
     * Bármely címzettlistára (1–50 elem, ismétlődő címekkel) és bármely
     * kiváltó módra (notifyAnnounced, notifyRegistrationOpen,
     * enqueueDueRegistrationOpenNotices) igaz, hogy a hívás után:
     * - a küldő hívásainak száma 0;
     * - az értesítés állapota 'queued', a queued_count az egyedi címek száma;
     * - egyedi címenként pontosan egy 'pending' sorelem jön létre, és a
     *   visszaadott 'queued' darabszám az egyedi címek száma.
     *
     * Mit jelent itt az „ismétlődő cím”: a users.email oszlop egyedi, ezért
     * két tag nem kaphatja ugyanazt a karaktersort. A címzettlekérdezés
     * (User::findAllForMailing()) így csak olyan ismétlődést adhat vissza,
     * ahol a címek kis- és nagybetűben vagy a szélső szóközökben (szóköz,
     * tabulátor) térnek el; a szolgáltatás ezeket egy címnek veszi (trim és
     * kisbetűsítés). A generátor ilyen változatokat állít elő, a pontosan
     * azonos karaktersorokat pedig összevonja, mert azokat a séma nem
     * engedné. Az SQLite teszt séma a kis- és nagybetűs változatokat is
     * elfogadja; MySQL-en (utf8mb4_unicode_ci) ezek közül a vezető
     * szóközös változat fordulhat elő.
     *
     * **Validates: Requirements 2.1, 2.2, 2.3, 2.5**
     */
    public function testRequestPathOnlyEnqueuesAndNeverSends(): void
    {
        $this->limitTo(100);

        $this->forAll(
            Generators::choose(1, self::MAX_RECIPIENTS),                 // a lista mérete
            Generators::vector(                                          // a lista elemei
                self::MAX_RECIPIENTS,
                Generators::tuple(
                    Generators::choose(0, self::BASE_ADDRESS_COUNT - 1), // alapcím
                    Generators::elements('plain', 'upper', 'capitalized', 'leading', 'trailing', 'tabs')
                )
            ),
            Generators::elements('announced', 'registration_open', 'due') // kiváltó mód
        )->then(function (int $listSize, array $entries, string $mode): void {
            $this->truncateTable('mail_queue');
            $this->truncateTable('competition_notifications');
            $this->truncateTable('competitions');
            $this->truncateTable('users');

            // A címzettlista: alapcímek változatai, a pontos ismétlések nélkül
            $addresses = [];
            foreach (array_slice($entries, 0, $listSize) as [$base, $variant]) {
                $addresses[] = self::addressVariant(sprintf('Tag%02d@Example.com', $base), $variant);
            }
            $addresses = array_values(array_unique($addresses));

            $expected = [];
            foreach ($addresses as $address) {
                $expected[mb_strtolower(trim($address), 'UTF-8')] = true;
            }
            $expected = array_keys($expected);
            sort($expected);

            $this->seedMailingMembers($addresses);
            $competition = $this->insertOpenCompetition();

            $mailer = new FakeMailer();
            $service = new NotificationService($this->db, $mailer);

            if ($mode === 'due') {
                $kind = CompetitionNotification::KIND_REGISTRATION_OPEN;
                $due = $service->enqueueDueRegistrationOpenNotices();

                $this->assertSame(
                    [['competition' => $competition['name'], 'queued' => count($expected)]],
                    $due,
                    'Az esedékes értesítés előjegyzése nem az egyedi címek számát adta'
                );
            } else {
                $kind = $mode === 'announced'
                    ? CompetitionNotification::KIND_ANNOUNCED
                    : CompetitionNotification::KIND_REGISTRATION_OPEN;
                $result = $mode === 'announced'
                    ? $service->notifyAnnounced($competition)
                    : $service->notifyRegistrationOpen($competition);

                $this->assertSame(
                    ['queued' => count($expected), 'skipped' => false, 'reason' => null],
                    $result,
                    'Az előjegyzés eredménye nem az egyedi címek száma'
                );
            }

            // A kérés útja egyetlen levelet sem küld
            $this->assertSame(0, $mailer->callCount(), "A(z) {$mode} mód a kérésen belül levelet küldött");

            // Egy 'queued' értesítés, az egyedi címek számával
            $stmt = $this->db->prepare(
                'SELECT id, status, queued_count FROM competition_notifications
                 WHERE competition_id = ? AND kind = ?'
            );
            $stmt->execute([$competition['id'], $kind]);
            $notifications = $stmt->fetchAll();

            $this->assertCount(1, $notifications, 'Nem pontosan egy értesítés jött létre');
            $this->assertSame(CompetitionNotification::STATUS_QUEUED, $notifications[0]['status']);
            $this->assertSame(count($expected), (int) $notifications[0]['queued_count']);

            // Egyedi címenként pontosan egy függő sorelem, ehhez az értesítéshez
            $rows = $this->db->query('SELECT notification_id, recipient, status FROM mail_queue')->fetchAll();
            $this->assertCount(count($expected), $rows, 'A sorelemek száma nem az egyedi címek száma');

            $actual = [];
            foreach ($rows as $row) {
                $this->assertSame($notifications[0]['id'], $row['notification_id']);
                $this->assertSame(MailQueue::STATUS_PENDING, $row['status']);
                $actual[] = mb_strtolower(trim($row['recipient']), 'UTF-8');
            }
            sort($actual);

            $this->assertSame($expected, $actual, 'Nem egyedi címenként egy sorelem jött létre');
        });
    }

    /**
     * Property 2: A feldolgozó minden sorelemet legfeljebb egyszer küld, és a
     * sort kiüríti
     *
     * Bármely sorméretre (0–60), adagméretre (1–25), címenkénti siker/hiba
     * vektorra és megszakítási mintára igaz:
     * - egy futás legfeljebb adagméretnyi send() hívást végez;
     * - minden cím legfeljebb egyszer szerepel a küldő hívásai között, a
     *   beragadt sorelemek címe egyszer sem;
     * - elég futás után minden sorelem végállapotban van (sent vagy failed);
     * - a hibás címek nem akadályozzák a többit: minden nem hibás, nem
     *   beragadt cím sent, a hibás cím failed a küldő hibaszövegével, a
     *   beragadt failed az „ismeretlen kimenetel” okkal.
     *
     * A megszakítási minta két forrásból áll:
     * - a futások előtt 'sending' állapotban, 10 percnél régebbi zárolással
     *   hagyott sorelemek (címenkénti 'stuck' jelölés);
     * - egy megszakadt feldolgozó, amely a $crashBeforeRun-adik futás előtt
     *   régi időbélyeggel zárol $crashClaim sorelemet, majd nem küld.
     *
     * **Validates: Requirements 2.4, 2.6, 3.1, 3.4**
     */
    public function testWorkerSendsEachItemAtMostOnceAndDrainsQueue(): void
    {
        $this->limitTo(100);

        $this->forAll(
            Generators::choose(0, self::MAX_QUEUE_SIZE),                 // sorméret
            Generators::choose(1, 25),                                   // adagméret
            Generators::vector(                                          // címenkénti kimenet
                self::MAX_QUEUE_SIZE,
                Generators::elements('ok', 'ok', 'ok', 'fail', 'stuck')
            ),
            Generators::choose(601, 7200),                               // a beragadt zárolás kora (s)
            Generators::choose(0, 2),                                    // a megszakadt futás helye
            Generators::choose(0, 10)                                    // a megszakadt futás által zárolt elemek
        )->then(function (
            int $queueSize,
            int $batchSize,
            array $outcomes,
            int $staleAge,
            int $crashBeforeRun,
            int $crashClaim
        ): void {
            $this->truncateTable('mail_queue');

            $outcomes = array_slice($outcomes, 0, $queueSize);
            $staleLockedAt = date('Y-m-d H:i:s', (int) $this->now - $staleAge);

            $failures = [];
            $stuck = [];
            $addresses = [];

            $mailer = new FakeMailer();
            $service = new MailQueueService($this->db, $mailer, null, fn (): float => $this->now);

            foreach ($outcomes as $i => $outcome) {
                $address = sprintf('tag%02d@example.com', $i);
                $addresses[] = $address;

                $this->assertTrue($service->enqueueOne('r:reg-' . $i, $address, 'Tárgy ' . $i, '<p>Levél ' . $i . '</p>'));

                if ($outcome === 'fail') {
                    $failures[$address] = 'SMTP hiba: ' . $address;
                    $mailer->failAddress($address, $failures[$address]);
                } elseif ($outcome === 'stuck') {
                    $stuck[$address] = true;
                }
            }

            if ($stuck !== []) {
                $placeholders = implode(', ', array_fill(0, count($stuck), '?'));
                $this->db->prepare(
                    "UPDATE mail_queue SET status = 'sending', locked_at = ?
                     WHERE recipient IN ({$placeholders})"
                )->execute([$staleLockedAt, ...array_keys($stuck)]);
            }

            // Elég futás: minden adag legalább egy függő elemet elvisz, a
            // megszakadt futás zárolásait a következő futás lezárja.
            $maxRuns = intdiv($queueSize + $batchSize - 1, $batchSize) + 2;

            for ($run = 0; $run < $maxRuns; $run++) {
                if ($run === $crashBeforeRun && $crashClaim > 0) {
                    // A megszakadt feldolgozó zárol, de küldés előtt leáll
                    $claimed = (new MailQueue($this->db))->claimNext($crashClaim, $staleLockedAt);
                    foreach ($claimed as $item) {
                        $stuck[$item['recipient']] = true;
                    }
                }

                $before = $mailer->callCount();
                $result = $service->processBatch($batchSize, 45);
                $calls = $mailer->callCount() - $before;

                $this->assertLessThanOrEqual($batchSize, $calls, "A(z) {$run}. futás több levelet küldött az adagméretnél");
                $this->assertSame($result['sent'] + $result['failed'], $calls, 'A futás eredménye nem egyezik a küldések számával');
                $this->assertSame(0, $result['released'], 'Rögzített órával nem járhat le az időkeret');
            }

            // Címenként legfeljebb egy hívás, beragadt címre egy sem
            $called = array_count_values($mailer->recipients());
            foreach ($called as $address => $count) {
                $this->assertSame(1, $count, "A(z) {$address} címre többször ment levél");
                $this->assertArrayNotHasKey($address, $stuck, "A beragadt {$address} sorelemet újraküldte");
            }

            // Minden sorelem végállapotban, a várt állapottal
            $rows = $this->db->query('SELECT recipient, status, last_error FROM mail_queue')->fetchAll();
            $this->assertCount($queueSize, $rows);

            foreach ($rows as $row) {
                $address = $row['recipient'];

                if (isset($stuck[$address])) {
                    $this->assertSame(MailQueue::STATUS_FAILED, $row['status'], "A beragadt {$address} nem zárult le");
                    $this->assertSame(MailQueue::STALE_ERROR, $row['last_error']);
                } elseif (isset($failures[$address])) {
                    $this->assertSame(MailQueue::STATUS_FAILED, $row['status'], "A hibás {$address} nem failed");
                    $this->assertSame($failures[$address], $row['last_error']);
                    $this->assertArrayHasKey($address, $called);
                } else {
                    $this->assertSame(MailQueue::STATUS_SENT, $row['status'], "A(z) {$address} nem ment ki");
                    $this->assertArrayHasKey($address, $called);
                }
            }

            // A hívások pontosan a nem beragadt címekre mentek
            $expectedCalled = array_values(array_diff($addresses, array_keys($stuck)));
            $actualCalled = array_keys($called);
            sort($expectedCalled);
            sort($actualCalled);
            $this->assertSame($expectedCalled, $actualCalled);
        });
    }

    /**
     * Property 3: Az előjegyzés idempotens (körlevél)
     *
     * Bármely fajtára (announced, registration_open), ismétlésszámra (1–5) és
     * címzettlistára igaz, hogy az előjegyzés ismételt hívása után:
     * - (verseny, fajta) páronként pontosan egy értesítés létezik, 'queued'
     *   állapotban, az egyedi címek számával;
     * - egyedi címenként pontosan egy sorelem létezik;
     * - a küldő hívásainak száma 0;
     * - az első hívás előjegyez, minden későbbi kihagyott.
     *
     * A registration_open fajtánál az ismétlésenkénti kiváltó is generált:
     * a szervezői gomb (notifyRegistrationOpen) és az ütemezett futás
     * (enqueueDueRegistrationOpenNotices) tetszőleges sorrendben váltakozik.
     * Az ütemezett futás a már előjegyzett versenyt nem látja esedékesnek,
     * ezért ismétléskor üres eredményt ad.
     *
     * **Validates: Requirements 2.10, 3.1, 3.2**
     */
    public function testNotificationEnqueueIsIdempotent(): void
    {
        $this->limitTo(100);

        $this->forAll(
            Generators::elements('announced', 'registration_open'),      // fajta
            Generators::choose(1, 5),                                    // ismétlésszám
            Generators::vector(5, Generators::elements('button', 'due')), // kiváltók (registration_open)
            Generators::choose(1, self::MAX_RECIPIENTS),                 // a lista mérete
            Generators::vector(                                          // a lista elemei
                self::MAX_RECIPIENTS,
                Generators::tuple(
                    Generators::choose(0, self::BASE_ADDRESS_COUNT - 1),
                    Generators::elements('plain', 'upper', 'capitalized', 'leading', 'trailing', 'tabs')
                )
            )
        )->then(function (string $kind, int $repetitions, array $triggers, int $listSize, array $entries): void {
            $this->truncateTable('mail_queue');
            $this->truncateTable('competition_notifications');
            $this->truncateTable('competitions');
            $this->truncateTable('users');

            $addresses = [];
            foreach (array_slice($entries, 0, $listSize) as [$base, $variant]) {
                $addresses[] = self::addressVariant(sprintf('Tag%02d@Example.com', $base), $variant);
            }
            $addresses = array_values(array_unique($addresses));

            $expected = [];
            foreach ($addresses as $address) {
                $expected[mb_strtolower(trim($address), 'UTF-8')] = true;
            }
            $expected = array_keys($expected);
            sort($expected);

            $this->seedMailingMembers($addresses);
            $competition = $this->insertOpenCompetition();

            $mailer = new FakeMailer();
            $service = new NotificationService($this->db, $mailer);

            for ($i = 0; $i < $repetitions; $i++) {
                $first = $i === 0;
                $trigger = $kind === CompetitionNotification::KIND_ANNOUNCED ? 'announced' : $triggers[$i];

                if ($trigger === 'due') {
                    $due = $service->enqueueDueRegistrationOpenNotices();
                    $this->assertSame(
                        $first ? [['competition' => $competition['name'], 'queued' => count($expected)]] : [],
                        $due,
                        "Az ütemezett futás {$i}. ismétlése nem a várt eredményt adta"
                    );
                    continue;
                }

                $result = $trigger === 'announced'
                    ? $service->notifyAnnounced($competition)
                    : $service->notifyRegistrationOpen($competition);

                $this->assertSame(
                    $first
                        ? ['queued' => count($expected), 'skipped' => false, 'reason' => null]
                        : ['queued' => 0, 'skipped' => true, 'reason' => NotificationService::REASON_ALREADY_QUEUED],
                    $result,
                    "A(z) {$trigger} kiváltó {$i}. ismétlése nem a várt eredményt adta"
                );
            }

            $this->assertSame(0, $mailer->callCount(), 'Az ismételt előjegyzés levelet küldött');

            // Páronként egy értesítés, és más fajtájú nem jött létre
            $notifications = $this->db->query(
                'SELECT id, competition_id, kind, status, queued_count FROM competition_notifications'
            )->fetchAll();

            $this->assertCount(1, $notifications, 'Nem pontosan egy értesítés létezik');
            $this->assertSame($competition['id'], $notifications[0]['competition_id']);
            $this->assertSame($kind, $notifications[0]['kind']);
            $this->assertSame(CompetitionNotification::STATUS_QUEUED, $notifications[0]['status']);
            $this->assertSame(count($expected), (int) $notifications[0]['queued_count']);

            // Egyedi címenként egy sorelem
            $rows = $this->db->query('SELECT notification_id, recipient FROM mail_queue')->fetchAll();
            $this->assertCount(count($expected), $rows, "{$repetitions} ismétlés után nem egyedi címenként egy sorelem van");

            $actual = [];
            foreach ($rows as $row) {
                $this->assertSame($notifications[0]['id'], $row['notification_id']);
                $actual[] = mb_strtolower(trim($row['recipient']), 'UTF-8');
            }
            sort($actual);

            $this->assertSame($expected, $actual);
        });
    }

    /**
     * Property 3: Az előjegyzés idempotens (visszaigazolás)
     *
     * Bármely nevezéshalmazra (1–10 nevezés), nevezésenkénti ismétlésszámra
     * (1–5) és címváltozatra igaz, hogy az enqueueOne('r:{id}', ...)
     * ismételt, egymásba fésült hívásai után nevezésenként pontosan egy
     * sorelem létezik; nevezésenként az első hívás true, minden későbbi
     * false, és a sorelem címe az első hívás (levágott) címe. A küldő
     * hívásainak száma 0.
     *
     * **Validates: Requirements 2.10, 3.1, 3.2**
     */
    public function testConfirmationEnqueueIsIdempotent(): void
    {
        $this->limitTo(100);

        $this->forAll(
            Generators::choose(1, 10),                                   // nevezések száma
            Generators::vector(10, Generators::choose(1, 5)),            // ismétlésszám nevezésenként
            Generators::vector(                                          // címváltozatok hívásonként
                50,
                Generators::elements('plain', 'upper', 'capitalized', 'leading', 'trailing', 'tabs')
            )
        )->then(function (int $registrationCount, array $repetitions, array $variants): void {
            $this->truncateTable('mail_queue');

            $mailer = new FakeMailer();
            $service = new MailQueueService($this->db, $mailer, null, fn (): float => $this->now);

            $repetitions = array_slice($repetitions, 0, $registrationCount);
            $firstAddress = [];
            $call = 0;

            // Körönként minden még ismétlendő nevezés egyszer: a hívások
            // egymásba fésülődnek
            for ($round = 0; $round < max($repetitions); $round++) {
                foreach ($repetitions as $i => $count) {
                    if ($round >= $count) {
                        continue;
                    }

                    $address = self::addressVariant(sprintf('Nevezo%02d@Example.com', $i), $variants[$call++]);
                    $added = $service->enqueueOne(
                        'r:reg-' . $i,
                        $address,
                        'Nevezés visszaigazolása',
                        '<p>Nevezés ' . $i . '</p>'
                    );

                    if ($round === 0) {
                        $this->assertTrue($added, "A(z) reg-{$i} első előjegyzése nem sikerült");
                        $firstAddress['r:reg-' . $i] = trim($address);
                    } else {
                        $this->assertFalse($added, "A(z) reg-{$i} {$round}. ismétlése újra előjegyzett");
                    }
                }
            }

            $this->assertSame(0, $mailer->callCount(), 'Az előjegyzés levelet küldött');

            $rows = $this->db->query(
                'SELECT dedupe_key, recipient, notification_id, status FROM mail_queue'
            )->fetchAll();
            $this->assertCount($registrationCount, $rows, 'Nem nevezésenként egy visszaigazolás van a sorban');

            foreach ($rows as $row) {
                $this->assertArrayHasKey($row['dedupe_key'], $firstAddress);
                $this->assertSame($firstAddress[$row['dedupe_key']], $row['recipient']);
                $this->assertNull($row['notification_id']);
                $this->assertSame(MailQueue::STATUS_PENDING, $row['status']);
            }

            $keys = array_column($rows, 'dedupe_key');
            $this->assertCount($registrationCount, array_unique($keys));
        });
    }

    /**
     * Property 4: A lezárás a valós eredményt rögzíti
     *
     * Bármely tagszámra (1–30), fajtára, címenkénti siker/hiba/beragadt
     * vektorra (címenként eltérő hibaszöveggel) és adagméretre (1–25) igaz,
     * hogy a sor kiürítése után:
     * - amíg van függő sorelem, az értesítés 'queued' marad;
     * - a recipient_count a 'sent', a failed_count a 'failed' sorelemek
     *   száma, és mindkettő a vektorból várt érték (a beragadt sorelem
     *   sikertelennek számít);
     * - legalább egy kiment levélnél az állapot 'sent' hibaüzenet nélkül,
     *   különben 'failed', és a last_error a legutóbb (a legkésőbbi
     *   zárolással) sikertelen sorelemek egyikének hibaszövege;
     * - ugyanannak a fajtának az újbóli kiváltása 'failed' értesítést
     *   újra előjegyez (ugyanaz az azonosító, 'queued', nullázott
     *   darabszámok, a régi sorelemek helyett tagonként egy új függő
     *   sorelem), 'sent' értesítést pedig kihagy, és semmit nem változtat.
     *
     * A 'no_success' mód a sikeres kimeneteket is hibára cseréli, hogy a
     * teljes kudarc (és így az újraelőjegyzés) gyakran előforduljon.
     *
     * A feldolgozó a NotificationService saját MailQueueService példánya,
     * amely valós órával fut és a finalize()-t hívja lezáróként; a beragadt
     * sorelemek zárolása ezért a valós időhöz képest régebbi 10 percnél.
     *
     * **Validates: Requirements 2.7, 2.8, 3.2**
     */
    public function testFinalizeRecordsActualOutcome(): void
    {
        $this->limitTo(100);

        $errors = [
            'SMTP hiba: a kapcsolódás nem sikerült',
            'SMTP hiba: hitelesítés sikertelen',
            'A címzett elutasítva',
        ];

        $this->forAll(
            Generators::elements('announced', 'registration_open'),      // fajta
            Generators::choose(1, 30),                                   // tagok száma
            Generators::vector(                                          // címenkénti kimenet és hibaszöveg
                30,
                Generators::tuple(
                    Generators::elements('ok', 'ok', 'fail', 'stuck'),
                    Generators::choose(0, count($errors) - 1)
                )
            ),
            Generators::elements('mixed', 'mixed', 'no_success'),        // kimeneti mód
            Generators::choose(1, 25),                                   // adagméret
            Generators::choose(601, 7200)                                // a beragadt zárolás kora (s)
        )->then(function (
            string $kind,
            int $memberCount,
            array $entries,
            string $mode,
            int $batchSize,
            int $staleAge
        ) use ($errors): void {
            $this->truncateTable('mail_queue');
            $this->truncateTable('competition_notifications');
            $this->truncateTable('competitions');
            $this->truncateTable('users');

            $addresses = [];
            $failures = [];
            $stuck = [];

            foreach (array_slice($entries, 0, $memberCount) as $i => [$outcome, $errorIndex]) {
                $address = sprintf('tag%02d@example.com', $i);
                $addresses[] = $address;

                if ($outcome === 'ok' && $mode === 'no_success') {
                    $outcome = 'fail';
                }

                if ($outcome === 'fail') {
                    $failures[$address] = $errors[$errorIndex] . ' (' . $address . ')';
                } elseif ($outcome === 'stuck') {
                    $stuck[$address] = true;
                }
            }

            $expectedFailed = count($failures) + count($stuck);
            $expectedSent = $memberCount - $expectedFailed;

            $this->seedMailingMembers($addresses);
            $competition = $this->insertOpenCompetition();

            $mailer = new FakeMailer($failures);
            $service = new NotificationService($this->db, $mailer);
            $trigger = fn (): array => $kind === CompetitionNotification::KIND_ANNOUNCED
                ? $service->notifyAnnounced($competition)
                : $service->notifyRegistrationOpen($competition);

            $this->assertSame(
                ['queued' => $memberCount, 'skipped' => false, 'reason' => null],
                $trigger(),
                'Az előjegyzés nem tagonként egy levelet jegyzett elő'
            );

            $notificationId = (string) $this->db->query(
                'SELECT id FROM competition_notifications'
            )->fetchColumn();

            // Megszakadt feldolgozó: küldés közben, régen zárolt sorelemek
            if ($stuck !== []) {
                $placeholders = implode(', ', array_fill(0, count($stuck), '?'));
                $this->db->prepare(
                    "UPDATE mail_queue SET status = 'sending', locked_at = ?
                     WHERE recipient IN ({$placeholders})"
                )->execute([date('Y-m-d H:i:s', time() - $staleAge), ...array_keys($stuck)]);
            }

            // Kiürítés: addig fut, amíg van függő vagy küldés alatti sorelem
            $worker = $service->getMailQueueService();
            $maxRuns = intdiv($memberCount + $batchSize - 1, $batchSize) + 2;
            $runs = 0;

            while ($this->countUnfinished($notificationId) > 0) {
                $this->assertLessThan($maxRuns, $runs, 'A sor nem ürült ki elég futás után');
                $this->assertSame(
                    CompetitionNotification::STATUS_QUEUED,
                    $this->fetchNotification($notificationId)['status'],
                    'Az értesítés függő sorelemek mellett lezárult'
                );

                $worker->processBatch($batchSize, 45);
                $runs++;
            }

            // A sorelemek állapota a vektor szerint
            $rows = $this->db->query(
                'SELECT id, recipient, status, last_error, locked_at FROM mail_queue'
            )->fetchAll();
            $this->assertCount($memberCount, $rows);

            $statusCounts = array_count_values(array_column($rows, 'status'));
            $this->assertSame($expectedSent, $statusCounts[MailQueue::STATUS_SENT] ?? 0);
            $this->assertSame($expectedFailed, $statusCounts[MailQueue::STATUS_FAILED] ?? 0);

            // A lezárás a valós darabszámokat rögzíti
            $notification = $this->fetchNotification($notificationId);
            $this->assertSame($expectedSent, (int) $notification['recipient_count'], 'A recipient_count nem a kiment levelek száma');
            $this->assertSame($expectedFailed, (int) $notification['failed_count'], 'A failed_count nem a sikertelen levelek száma');
            $this->assertSame($memberCount, (int) $notification['queued_count']);
            $this->assertNotNull($notification['sent_at'], 'A lezárás időpontja hiányzik');

            if ($expectedSent > 0) {
                $this->assertSame(CompetitionNotification::STATUS_SENT, $notification['status']);
                $this->assertNull($notification['last_error'], 'Sikeres értesítésnél hibaüzenet maradt');
            } else {
                $this->assertSame(CompetitionNotification::STATUS_FAILED, $notification['status']);

                // A legutóbbi hiba: a legkésőbb zárolt sikertelen sorelemeké
                $latestLock = max(array_column($rows, 'locked_at'));
                $latestErrors = [];
                foreach ($rows as $row) {
                    if ($row['locked_at'] === $latestLock) {
                        $latestErrors[] = $row['last_error'];
                    }
                }

                $this->assertNotSame('', (string) $notification['last_error']);
                $this->assertContains(
                    $notification['last_error'],
                    $latestErrors,
                    'A last_error nem a legutóbbi sikertelen levél hibája'
                );
                $this->assertContains(
                    $notification['last_error'],
                    [...array_values($failures), MailQueue::STALE_ERROR],
                    'A last_error nem a beállított hibák egyike'
                );
            }

            // Újbóli kiváltás: 'failed' újra előjegyezhető, 'sent' nem
            $callsBefore = $mailer->callCount();
            $oldIds = array_column($rows, 'id');
            $retry = $trigger();

            $this->assertSame($callsBefore, $mailer->callCount(), 'Az újbóli kiváltás levelet küldött');
            $this->assertCount(
                1,
                $this->db->query('SELECT id FROM competition_notifications')->fetchAll(),
                'Az újbóli kiváltás új értesítést hozott létre'
            );

            if ($expectedSent === 0) {
                $this->assertSame(['queued' => $memberCount, 'skipped' => false, 'reason' => null], $retry);

                $requeued = $this->fetchNotification($notificationId);
                $this->assertSame(CompetitionNotification::STATUS_QUEUED, $requeued['status']);
                $this->assertSame($memberCount, (int) $requeued['queued_count']);
                $this->assertSame(0, (int) $requeued['recipient_count']);
                $this->assertSame(0, (int) $requeued['failed_count']);
                $this->assertNull($requeued['last_error']);

                $newRows = $this->db->query('SELECT id, notification_id, status FROM mail_queue')->fetchAll();
                $this->assertCount($memberCount, $newRows, 'Az újraelőjegyzés nem tagonként egy sorelemet hozott létre');
                $this->assertSame([], array_intersect($oldIds, array_column($newRows, 'id')), 'A régi sorelemek megmaradtak');

                foreach ($newRows as $row) {
                    $this->assertSame($notificationId, $row['notification_id']);
                    $this->assertSame(MailQueue::STATUS_PENDING, $row['status']);
                }
            } else {
                $this->assertSame(
                    ['queued' => 0, 'skipped' => true, 'reason' => NotificationService::REASON_ALREADY_QUEUED],
                    $retry
                );
                $this->assertSame($notification, $this->fetchNotification($notificationId), 'A kiküldött értesítés megváltozott');
                $this->assertSame(
                    $rows,
                    $this->db->query('SELECT id, recipient, status, last_error, locked_at FROM mail_queue')->fetchAll(),
                    'A kiküldött értesítés sorelemei megváltoztak'
                );
            }
        });
    }

    /**
     * Property 6: Sikeres nevezés egy visszaigazolást jegyez elő, elutasított
     * egyet sem
     *
     * Bármely nevezőadatra (név ékezetekkel és HTML-különlegességekkel, cím,
     * telefon), versenynévre, belépési pontra (registerForCompetition,
     * registerSelf, registerAsAdmin fiókkal vagy fiók nélkül) és elutasítási
     * okra (nincs, még nem nyílt meg, lejárt, ismétlődő) igaz:
     * - sikeres nevezés után pontosan egy sorelem létezik: kulcsa
     *   'r:{registration_id}', címzettje a nevező címe, tárgya és HTML-je a
     *   buildRegistrationConfirmation() eredménye, notification_id NULL,
     *   állapota 'pending';
     * - elutasított nevezés a jelenlegi hibaüzenettel és kóddal dob, nem
     *   rögzít nevezést, és nem jegyez elő sorelemet;
     * - ismétlődő nevezésnél az első rögzítve marad a saját egy sorelemével,
     *   a második nem hoz létre újat;
     * - a küldő hívásainak száma minden esetben 0.
     *
     * A lejárt határidő a registerAsAdmin() útján szándékosan nem utasít
     * el (a szervező a határidő után is felvihet nevezést), ezért ott a
     * „lejárt” eset sikeres nevezésnek számít, és egy visszaigazolást jegyez
     * elő.
     *
     * **Validates: Requirements 2.9, 3.11**
     */
    public function testRegistrationEnqueuesOneConfirmationAndRejectionNone(): void
    {
        $this->limitTo(100);

        $this->forAll(
            Generators::tuple(                                           // nevező neve
                Generators::elements('Kovács', 'Szűcs', 'Öllős', "O'Brien", 'Nagy & Társa', '<Kis>'),
                Generators::elements('Péter', 'Ödön', 'Írisz', 'Űrsula', '"Pisti"', 'Anna')
            ),
            Generators::tuple(                                           // nevező címe
                Generators::elements('kovacs.peter', 'szucs_odon', 'nagy+verseny', 'Anna.Kis'),
                Generators::choose(0, 999),
                Generators::elements('example.com', 'Example.HU', 'posta.example.org')
            ),
            Generators::choose(0, 9999999),                              // telefonszám
            Generators::elements('registerForCompetition', 'registerSelf', 'registerAsAdmin'), // belépési pont
            Generators::bool(),                                          // registerAsAdmin: fiókhoz kötött-e
            Generators::elements('none', 'not_open', 'expired', 'duplicate'), // elutasítási ok
            Generators::bool(),                                          // nyitódátum nélküli verseny
            Generators::elements('Tavaszi kupa', 'Őszi bajnokság & döntő', '<Évzáró> "Nagydíj"')
        )->then(function (
            array $nameParts,
            array $emailParts,
            int $phoneNumber,
            string $entry,
            bool $withAccount,
            string $rejection,
            bool $noOpensAt,
            string $competitionName
        ): void {
            $this->truncateTable('mail_queue');
            $this->truncateTable('registrations');
            $this->truncateTable('competitions');
            $this->truncateTable('users');

            $registrant = [
                'fullName' => $nameParts[0] . ' ' . $nameParts[1],
                'email' => sprintf('%s%03d@%s', $emailParts[0], $emailParts[1], $emailParts[2]),
                'phone' => sprintf('+36 30 %03d %04d', intdiv($phoneNumber, 10000), $phoneNumber % 10000),
            ];

            $usesAccount = $entry === 'registerSelf' || ($entry === 'registerAsAdmin' && $withAccount);
            $userId = $usesAccount ? 'user-p6' : null;

            if ($userId !== null) {
                $this->db->prepare(
                    'INSERT INTO users (id, name, email, phone, password_hash) VALUES (?, ?, ?, ?, ?)'
                )->execute([$userId, $registrant['fullName'], $registrant['email'], $registrant['phone'], 'hash']);
            }

            // A nevezési időablak az elutasítási ok szerint, valós órához
            // mérve, mert a szolgáltatás new \DateTime()-mal ellenőriz
            $opensAt = match (true) {
                $rejection === 'not_open' => date('Y-m-d H:i:s', strtotime('+2 days')),
                $noOpensAt => null,
                default => date('Y-m-d H:i:s', strtotime('-3 days')),
            };
            $deadline = $rejection === 'expired'
                ? date('Y-m-d H:i:s', strtotime('-1 day'))
                : date('Y-m-d H:i:s', strtotime('+7 days'));

            $competition = [
                'id' => 'comp-' . bin2hex(random_bytes(4)),
                'name' => $competitionName,
                'date' => date('Y-m-d H:i:s', strtotime($deadline . ' +1 day')),
                'venue' => 'Klubhelyiség',
                'registration_opens_at' => $opensAt,
                'registration_deadline' => $deadline,
            ];

            $this->db->prepare(
                'INSERT INTO competitions (id, name, date, venue, registration_opens_at, registration_deadline)
                 VALUES (:id, :name, :date, :venue, :registration_opens_at, :registration_deadline)'
            )->execute($competition);

            $mailer = new FakeMailer();
            $service = new CompetitionService($this->db, $mailer);

            $expectedMessage = $mailer->buildRegistrationConfirmation([
                'competitionName' => $competition['name'],
                'competitionDate' => $competition['date'],
                'competitionVenue' => $competition['venue'],
                'fullName' => $registrant['fullName'],
                'email' => $registrant['email'],
                'phone' => $registrant['phone'],
            ]);

            $register = fn (): array => match ($entry) {
                'registerForCompetition' => $service->registerForCompetition($competition['id'], $registrant),
                'registerSelf' => $service->registerSelf(
                    $competition['id'],
                    ['id' => $userId, 'name' => $registrant['fullName'], 'email' => $registrant['email']],
                    $registrant['phone']
                ),
                'registerAsAdmin' => $service->registerAsAdmin($competition['id'], $registrant, $userId),
            };

            // A várt elutasítás: [üzenet, kód], vagy null sikeres nevezésnél
            $expectedRejection = match ($rejection) {
                'none' => null,
                'not_open' => ['A nevezés még nem nyílt meg erre a versenyre', AppException::FORBIDDEN],
                'expired' => $entry === 'registerAsAdmin'
                    ? null
                    : ['A nevezési határidő lejárt', AppException::DEADLINE_PASSED],
                'duplicate' => [
                    match (true) {
                        $entry === 'registerSelf' => 'Erre a versenyre már neveztél',
                        $entry === 'registerAsAdmin' && $withAccount => 'Ez a fiók már nevezett erre a versenyre',
                        default => 'Ezzel az e-mail címmel már történt nevezés erre a versenyre',
                    },
                    AppException::DUPLICATE_ENTRY,
                ],
            };

            // Ismétlődő nevezés: az első sikeres, a második ugyanazon az úton jön
            $first = $rejection === 'duplicate' ? $register() : null;

            $caught = null;
            $result = null;
            try {
                $result = $register();
            } catch (AppException $e) {
                $caught = $e;
            }

            $this->assertSame(0, $mailer->callCount(), "A(z) {$entry} nevezés a kérésen belül levelet küldött");

            $registrations = $this->db->query('SELECT id, email FROM registrations')->fetchAll();
            $rows = $this->db->query(
                'SELECT dedupe_key, recipient, subject, html, notification_id, status FROM mail_queue'
            )->fetchAll();

            if ($expectedRejection !== null) {
                $this->assertNotNull($caught, "A(z) {$entry} úton a(z) {$rejection} nevezés nem lett elutasítva");
                $this->assertSame($expectedRejection[0], $caught->getMessage(), 'Az elutasítás üzenete megváltozott');
                $this->assertSame($expectedRejection[1], $caught->getCode(), 'Az elutasítás kódja megváltozott');
            } else {
                $this->assertNull($caught, "A(z) {$entry} úton a nevezés váratlanul elutasítva: " . $caught?->getMessage());
            }

            if ($expectedRejection !== null && $first === null) {
                // Elutasítás mentés előtt: se nevezés, se sorelem
                $this->assertSame([], $registrations, 'Az elutasított nevezés mégis rögzült');
                $this->assertSame([], $rows, 'Az elutasított nevezés visszaigazolást jegyzett elő');
                return;
            }

            // Sikeres (vagy az ismétlődő eset első) nevezés: egy nevezés, egy sorelem
            $registration = $first ?? $result;
            $this->assertIsArray($registration);
            $this->assertCount(1, $registrations, 'Nem pontosan egy nevezés rögzült');
            $this->assertSame($registration['id'], $registrations[0]['id']);

            $this->assertCount(1, $rows, 'Nem pontosan egy visszaigazolás került a sorba');
            $this->assertSame('r:' . $registration['id'], $rows[0]['dedupe_key']);
            $this->assertSame($registrant['email'], $rows[0]['recipient'], 'A visszaigazolás nem a nevező címére szól');
            $this->assertSame($expectedMessage['subject'], $rows[0]['subject']);
            $this->assertSame($expectedMessage['html'], $rows[0]['html']);
            $this->assertNull($rows[0]['notification_id']);
            $this->assertSame(MailQueue::STATUS_PENDING, $rows[0]['status']);
        });
    }

    /**
     * Egy értesítés függő vagy küldés alatti sorelemeinek száma.
     */
    private function countUnfinished(string $notificationId): int
    {
        $stmt = $this->db->prepare(
            'SELECT COUNT(*) FROM mail_queue WHERE notification_id = ? AND status IN (?, ?)'
        );
        $stmt->execute([$notificationId, MailQueue::STATUS_PENDING, MailQueue::STATUS_SENDING]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Egy értesítés sora.
     *
     * @return array<string, mixed>
     */
    private function fetchNotification(string $notificationId): array
    {
        $stmt = $this->db->prepare(
            'SELECT id, status, queued_count, recipient_count, failed_count, last_error, sent_at
             FROM competition_notifications WHERE id = ?'
        );
        $stmt->execute([$notificationId]);

        return $stmt->fetch();
    }

    /**
     * Egy cím kis- és nagybetűs vagy szélső szóközös változata.
     */
    private static function addressVariant(string $address, string $variant): string
    {
        return match ($variant) {
            'plain' => strtolower($address),
            'upper' => strtoupper($address),
            'capitalized' => $address,
            'leading' => ' ' . strtolower($address),
            'trailing' => strtolower($address) . '  ',
            'tabs' => "\t" . strtoupper($address) . "\t",
        };
    }

    /**
     * Tagok a megadott címekkel, egy címhez egy tag.
     *
     * @param array<string> $addresses
     */
    private function seedMailingMembers(array $addresses): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO users (id, name, email, phone, password_hash) VALUES (?, ?, ?, ?, ?)'
        );

        foreach ($addresses as $i => $address) {
            $stmt->execute([sprintf('user-%03d', $i), sprintf('Tag %03d', $i), $address, '+36301234567', 'hash']);
        }
    }

    /**
     * Esedékes verseny: a nevezés egy órája nyitott, a határidő egy hét múlva
     * jár le, és még nincs értesítése.
     *
     * @return array<string, mixed>
     */
    private function insertOpenCompetition(): array
    {
        $competition = [
            'id' => 'comp-' . bin2hex(random_bytes(4)),
            'name' => 'Tavaszi kupa',
            'date' => date('Y-m-d H:i:s', strtotime('+14 days')),
            'venue' => 'Klubhelyiség',
            'registration_opens_at' => date('Y-m-d H:i:s', strtotime('-1 hour')),
            'registration_deadline' => date('Y-m-d H:i:s', strtotime('+7 days')),
        ];

        $this->db->prepare(
            'INSERT INTO competitions (id, name, date, venue, registration_opens_at, registration_deadline)
             VALUES (:id, :name, :date, :venue, :registration_opens_at, :registration_deadline)'
        )->execute($competition);

        return $competition;
    }
}
