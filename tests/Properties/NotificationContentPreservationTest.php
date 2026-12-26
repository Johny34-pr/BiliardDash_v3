<?php

declare(strict_types=1);

namespace Tests\Properties;

use App\Models\CompetitionNotification;
use App\Services\EmailService;
use App\Services\NotificationService;
use Eris\Generators;
use Eris\TestTrait;
use Tests\Support\FakeMailer;
use Tests\TestCase;

/**
 * Megőrzési tulajdonságteszt: a versenyértesítő levél tartalma változatlan.
 *
 * A javítatlan kódon a küldő (FakeMailer) által kapott tárgyat és HTML-t, a
 * háttérküldésre átállás után a mail_queue sorelemeinek tárgyát és HTML-jét
 * veti össze ugyanazzal a várt értékkel. A tényleges levelek lekérése egyetlen
 * segédmetóduson (actualMails()) át történik, így a teszt a javítás után is
 * változtatás nélkül futtatható.
 *
 * A várt érték a kiküldési úttól függetlenül készül: a tárgy rögzített
 * előtaggal, a HTML a változatlan törzsépítő metódusokból és a wrapHtml()
 * burkolatból. Emellett a teszt közvetlenül is ellenőrzi, hogy a levélben a
 * versenyadatok escape-elve és a várt formátumban szerepelnek.
 */
class NotificationContentPreservationTest extends TestCase
{
    use TestTrait;

    /** Ékezetes betűk és HTML-különlegességek a nevekhez és helyszínekhez */
    private const CHARS = [
        'a', 'K', 'x', ' ', 'Á', 'á', 'é', 'Í', 'ó', 'Ö', 'ő', 'Ű', 'ü',
        '<', '>', '&', '"', "'", '/', ';', '#',
    ];

    /** Rögzített kiindulópont a dátumokhoz, hogy a futás ne függjön a mai naptól */
    private const BASE_TIMESTAMP = 1767268800; // 2026-01-01 12:00:00 UTC

    protected function setUp(): void
    {
        parent::setUp();

        // A modellek MySQL NOW()-t használhatnak, ezt SQLite-on pótoljuk
        $this->db->sqliteCreateFunction('NOW', static fn (): string => date('Y-m-d H:i:s'));
    }

    /**
     * Property 5: A levél tartalma változatlan
     *
     * Bármely versenyadatra (név, dátum, helyszín, határidő, nyitódátum vagy
     * annak hiánya) és mindkét értesítésfajtára igaz, hogy minden tag pontosan
     * egy levelet kap, a levél egyetlen címzettnek szól, a tárgya a régi
     * dispatch() által küldött tárgy, a HTML-je pedig wrapHtml(subject, body).
     *
     * **Validates: Requirements 3.5**
     */
    public function testNotificationContentIsUnchanged(): void
    {
        $this->limitTo(100);

        $this->forAll(
            $this->textGenerator(),                                   // név
            $this->textGenerator(),                                   // helyszín
            Generators::choose(1, 400),                               // verseny: napok a kiindulóponttól
            Generators::choose(0, 1439),                              // verseny: perc a napon belül
            Generators::choose(0, 30),                                // határidő: napok a verseny előtt
            Generators::oneOf(Generators::constant(null), Generators::choose(1, 60)), // nyitás: napok a határidő előtt
            Generators::elements(
                CompetitionNotification::KIND_ANNOUNCED,
                CompetitionNotification::KIND_REGISTRATION_OPEN
            ),
            Generators::choose(1, 5)                                  // tagok száma
        )->then(function (
            string $name,
            string $venue,
            int $dayOffset,
            int $minuteOfDay,
            int $deadlineDaysBefore,
            ?int $opensDaysBeforeDeadline,
            string $kind,
            int $memberCount
        ): void {
            $this->resetData();

            $members = $this->seedMembers($memberCount);
            $competition = $this->createCompetition(
                $name,
                $venue,
                $dayOffset,
                $minuteOfDay,
                $deadlineDaysBefore,
                $opensDaysBeforeDeadline
            );

            $mailer = new FakeMailer();
            $service = new NotificationService($this->db, $mailer);

            $result = $kind === CompetitionNotification::KIND_ANNOUNCED
                ? $service->notifyAnnounced($competition)
                : $service->notifyRegistrationOpen($competition);

            $this->assertFalse($result['skipped'], 'Az értesítés váratlanul kimaradt: ' . ($result['reason'] ?? ''));

            // A javított kódon a kérés útja nem küld: az összevetett levelek
            // kizárólag a mail_queue sorelemeiből származnak
            $this->assertSame(0, $mailer->callCount(), 'A kérés útja közvetlenül küldött levelet');

            [$expectedSubject, $expectedHtml] = $this->expectedMail($service, $kind, $competition);
            $mails = $this->actualMails($mailer);

            // Címzettenként egy levél, minden levél egyetlen címzettnek
            $recipients = array_column($mails, 'to');
            sort($recipients);
            $this->assertSame($members, $recipients, 'Nem minden tag kapott pontosan egy levelet');

            foreach ($mails as $mail) {
                $this->assertStringNotContainsString(',', $mail['to'], 'Egy levél több címzettnek szólt');
                $this->assertStringNotContainsString(';', $mail['to'], 'Egy levél több címzettnek szólt');
                $this->assertSame($expectedSubject, $mail['subject'], 'A levél tárgya megváltozott');
                $this->assertSame($expectedHtml, $mail['html'], 'A levél HTML-je megváltozott');
            }

            $this->assertContentInvariants($kind, $competition, $expectedHtml);
        });
    }

    // ------------------------------------------------------------------
    // Segédmetódusok
    // ------------------------------------------------------------------

    /**
     * A ténylegesen küldött vagy (a javítás után) előjegyzett levelek.
     *
     * Javítatlan kód: a küldő hívásai. Javított kód: a mail_queue sorelemei
     * (ott a küldő nem hívódik meg a kérés útján). A kettő összege mindkét
     * esetben a teljes levélkészlet.
     *
     * @return list<array{to:string, subject:string, html:string}>
     */
    private function actualMails(FakeMailer $mailer): array
    {
        $mails = $mailer->getCalls();

        if ($this->tableExists('mail_queue')) {
            $rows = $this->db->query('SELECT recipient, subject, html FROM mail_queue')->fetchAll();
            foreach ($rows as $row) {
                $mails[] = [
                    'to' => (string) $row['recipient'],
                    'subject' => (string) $row['subject'],
                    'html' => (string) $row['html'],
                ];
            }
        }

        return $mails;
    }

    /**
     * A várt tárgy és HTML, a kiküldési úttól függetlenül.
     *
     * A tárgy rögzített előtaggal készül. A törzs a változatlan (privát)
     * törzsépítő metódusokból, a burkolat egy külön EmailService példány
     * wrapHtml() metódusából jön.
     *
     * @param array<string, mixed> $competition
     * @return array{0:string, 1:string}
     */
    private function expectedMail(NotificationService $service, string $kind, array $competition): array
    {
        if ($kind === CompetitionNotification::KIND_ANNOUNCED) {
            $subject = 'Új verseny: ' . $competition['name'];
            $builder = 'buildAnnouncedBody';
        } else {
            $subject = 'Megnyílt a nevezés: ' . $competition['name'];
            $builder = 'buildRegistrationOpenBody';
        }

        $body = (new \ReflectionMethod(NotificationService::class, $builder))->invoke($service, $competition);

        return [$subject, $this->referenceWrapper()->wrapHtml($subject, $body)];
    }

    /**
     * Közvetlen tartalmi ellenőrzés: a versenyadatok escape-elve és a régi
     * formátumban szerepelnek a levélben.
     *
     * @param array<string, mixed> $competition
     */
    private function assertContentInvariants(string $kind, array $competition, string $html): void
    {
        $escape = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');

        $this->assertStringContainsString('<h2 style="margin: 0 0 10px; font-size: 18px; color: #166534;">'
            . $escape($competition['name']) . '</h2>', $html);
        $this->assertStringContainsString('<td style="padding: 5px 0;">' . $escape($competition['venue']) . '</td>', $html);
        $this->assertStringContainsString(date('Y. m. d.', strtotime($competition['date'])), $html);
        $this->assertStringContainsString(
            date('Y. m. d. H:i', strtotime($competition['registration_deadline'])),
            $html
        );
        $this->assertStringContainsString(siteUrl('/nevezes/' . $competition['id']), $html);
        $this->assertStringContainsString('Okányi Biliárd Klub', $html);

        if ($kind === CompetitionNotification::KIND_ANNOUNCED) {
            if ($competition['registration_opens_at'] === null) {
                $this->assertStringContainsString('A nevezés már nyitva van', $html);
            } else {
                $this->assertStringContainsString(
                    '<p>A nevezés <strong>'
                        . date('Y. m. d. H:i', strtotime($competition['registration_opens_at']))
                        . '</strong> időpontban nyílik meg.',
                    $html
                );
            }
        } else {
            $this->assertStringContainsString('Nevezés leadása', $html);
        }
    }

    /**
     * Rövid szöveg ékezetes betűkkel és HTML-különlegességekkel; mindig
     * betűvel kezdődik, hogy ne legyen üres.
     */
    private function textGenerator(): \Eris\Generator
    {
        return Generators::map(
            static fn (array $chars): string => 'K' . mb_substr(implode('', $chars), 0, 80),
            Generators::seq(Generators::elements(...self::CHARS))
        );
    }

    private function referenceWrapper(): EmailService
    {
        return new FakeMailer();
    }

    private function resetData(): void
    {
        if ($this->tableExists('mail_queue')) {
            $this->truncateTable('mail_queue');
        }
        $this->truncateTable('competition_notifications');
        $this->truncateTable('competitions');
        $this->truncateTable('users');
    }

    private function tableExists(string $table): bool
    {
        $stmt = $this->db->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ?");
        $stmt->execute([$table]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * @return list<string> a tagok címei, rendezve
     */
    private function seedMembers(int $count): array
    {
        $stmt = $this->db->prepare(
            'INSERT INTO users (id, name, email, phone, password_hash) VALUES (?, ?, ?, ?, ?)'
        );

        $emails = [];
        for ($i = 1; $i <= $count; $i++) {
            $email = sprintf('tag%03d@example.com', $i);
            $stmt->execute([sprintf('user-%03d', $i), sprintf('Tag %03d', $i), $email, '+36301234567', 'hash']);
            $emails[] = $email;
        }
        sort($emails);

        return $emails;
    }

    /**
     * @return array<string, mixed>
     */
    private function createCompetition(
        string $name,
        string $venue,
        int $dayOffset,
        int $minuteOfDay,
        int $deadlineDaysBefore,
        ?int $opensDaysBeforeDeadline
    ): array {
        $dateTs = self::BASE_TIMESTAMP + $dayOffset * 86400 + $minuteOfDay * 60;
        $deadlineTs = $dateTs - $deadlineDaysBefore * 86400;
        $opensTs = $opensDaysBeforeDeadline === null ? null : $deadlineTs - $opensDaysBeforeDeadline * 86400;

        $competition = [
            'id' => 'comp-' . bin2hex(random_bytes(4)),
            'name' => $name,
            'date' => date('Y-m-d H:i:s', $dateTs),
            'venue' => $venue,
            'registration_opens_at' => $opensTs === null ? null : date('Y-m-d H:i:s', $opensTs),
            'registration_deadline' => date('Y-m-d H:i:s', $deadlineTs),
        ];

        $this->db->prepare(
            'INSERT INTO competitions (id, name, date, venue, registration_opens_at, registration_deadline)
             VALUES (:id, :name, :date, :venue, :registration_opens_at, :registration_deadline)'
        )->execute($competition);

        return $competition;
    }
}
