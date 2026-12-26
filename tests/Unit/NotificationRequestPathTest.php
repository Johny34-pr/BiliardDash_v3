<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\NotificationService;
use Tests\Support\FakeMailer;
use Tests\TestCase;

/**
 * Felderítő teszt: a kérés útja nem küldhet levelet.
 *
 * A szervezői kérésekből (verseny mentése, kézi értesítés, vezérlőpult)
 * hívott értesítő metódusoknak csak előjegyezniük szabad a leveleket. A
 * javítatlan kódon ezek a hívások címzettenként egy EmailService::send()
 * hívást végeztek a kérésen belül, ezért 40 tagnál 40 küldés történt; a teszt
 * ott bukott, és a bukás a gyökérokot rögzítette. A javítás után a hívások
 * 0 levelet küldenek, és tagonként egy függő sorelemet jegyeznek elő.
 *
 * **Validates: Requirements 1.1, 1.2, 1.3, 1.4, 2.1, 2.2, 2.3**
 */
class NotificationRequestPathTest extends TestCase
{
    private const MEMBER_COUNT = 40;

    private FakeMailer $mailer;
    private NotificationService $service;

    protected function setUp(): void
    {
        parent::setUp();

        // A CompetitionNotification::findDueForRegistrationOpen() MySQL NOW()-t
        // használ, ezt az SQLite-on PHP függvénnyel pótoljuk.
        $this->db->sqliteCreateFunction('NOW', static fn (): string => date('Y-m-d H:i:s'));

        $this->seedMembers(self::MEMBER_COUNT);

        $this->mailer = new FakeMailer();
        $this->service = new NotificationService($this->db, $this->mailer);
    }

    public function testNotifyAnnouncedDoesNotSendDuringRequest(): void
    {
        $competition = $this->createCompetition('Tavaszi kupa', null);

        $this->service->notifyAnnounced($competition);

        $this->assertNoSendCalls('notifyAnnounced()');
        $this->assertAllMembersQueued('notifyAnnounced()');
    }

    public function testNotifyRegistrationOpenDoesNotSendDuringRequest(): void
    {
        $competition = $this->createCompetition('Nyári kupa', null);

        $this->service->notifyRegistrationOpen($competition);

        $this->assertNoSendCalls('notifyRegistrationOpen()');
        $this->assertAllMembersQueued('notifyRegistrationOpen()');
    }

    public function testDueRegistrationOpenNoticesDoNotSendDuringRequest(): void
    {
        // Nyitott nevezés, jövőbeli határidő, még nincs értesítés: esedékes
        $this->createCompetition('Őszi kupa', date('Y-m-d H:i:s', strtotime('-1 hour')));

        $this->service->enqueueDueRegistrationOpenNotices();

        $this->assertNoSendCalls('enqueueDueRegistrationOpenNotices()');
        $this->assertAllMembersQueued('enqueueDueRegistrationOpenNotices()');
    }

    /**
     * A küldés helyett minden tagnak pontosan egy függő sorelem jött létre,
     * vagyis a 0 küldési hívás előjegyzést jelent, nem kimaradt értesítést.
     */
    private function assertAllMembersQueued(string $entryPoint): void
    {
        $recipients = $this->db
            ->query("SELECT recipient FROM mail_queue WHERE status = 'pending' ORDER BY recipient")
            ->fetchAll(\PDO::FETCH_COLUMN);

        $expected = array_map(
            static fn (int $i): string => sprintf('tag%03d@example.com', $i),
            range(1, self::MEMBER_COUNT)
        );

        $this->assertSame(
            $expected,
            $recipients,
            sprintf('%s nem jegyzett elő pontosan egy függő levelet minden tagnak', $entryPoint)
        );
    }

    private function assertNoSendCalls(string $entryPoint): void
    {
        $this->assertSame(
            0,
            $this->mailer->callCount(),
            sprintf(
                '%s a kérésen belül %d levelet küldött %d tag mellett (címzettek: %s)',
                $entryPoint,
                $this->mailer->callCount(),
                self::MEMBER_COUNT,
                implode(', ', array_slice($this->mailer->recipients(), 0, 3)) . ', ...'
            )
        );
    }

    private function seedMembers(int $count): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO users (id, name, email, phone, password_hash) VALUES (?, ?, ?, ?, ?)'
        );

        for ($i = 1; $i <= $count; $i++) {
            $stmt->execute([
                sprintf('user-%03d', $i),
                sprintf('Tag %03d', $i),
                sprintf('tag%03d@example.com', $i),
                '+36301234567',
                'hash',
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function createCompetition(string $name, ?string $opensAt): array
    {
        $competition = [
            'id' => 'comp-' . bin2hex(random_bytes(4)),
            'name' => $name,
            'date' => date('Y-m-d H:i:s', strtotime('+14 days')),
            'venue' => 'Klubhelyiség',
            'registration_opens_at' => $opensAt,
            'registration_deadline' => date('Y-m-d H:i:s', strtotime('+7 days')),
        ];

        $this->db->prepare(
            'INSERT INTO competitions (id, name, date, venue, registration_opens_at, registration_deadline)
             VALUES (:id, :name, :date, :venue, :registration_opens_at, :registration_deadline)'
        )->execute($competition);

        return $competition;
    }
}
