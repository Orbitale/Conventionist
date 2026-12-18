<?php

declare(strict_types=1);

namespace App\Tests\Demo;

use App\DataFixtures\LiveEventFixtures;
use App\Entity\Event;
use App\Entity\Session;
use App\State\Schedule\ScheduleReader;
use App\State\Schedule\SessionPlacement;
use App\Tests\Security\Tooling\Services;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * DEMO-01 : le jeu d'exemple chargé **en entier** est cohérent, et chaque rôle y trouve de quoi faire.
 */
final class ExampleDataTest extends DemoTestCase
{
    protected bool $demo = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadExampleData();
    }

    private function eventId(string $slug): string
    {
        $this->api->as($this->account('GE'))->get('/api/events');

        return $this->memberId('slug', $slug);
    }

    public function testTwoVenuesAndOneEventInEachState(): void
    {
        $this->api->as($this->account('GL'))->get('/api/venues');
        $venues = array_column($this->api->members(), 'id', 'name');
        self::assertEqualsCanonicalizing(['Maison des associations', 'Halle aux blés'], array_keys($venues));
        foreach ($venues as $name => $id) {
            self::assertIsString($id);
            $this->api->get('/api/venues/'.$id.'/maps');
            $published = array_find($this->api->members(), static fn (array $map): bool => true === $map['published']);
            self::assertNotNull($published, $name);
            self::assertIsString($published['id']);
            // Numéros déjà dans l'ordre de PLAN-07.
            $this->api->post('/api/maps/'.$published['id'].'/renumber?dryRun=true', ['version' => $published['version']]);
            self::assertStatus(200, $this->api);
            self::assertSame([], $this->api->members('changes'), $name);
        }

        $this->api->as($this->account('GE'))->get('/api/events');
        $statuses = array_column($this->api->members(), 'status');
        sort($statuses);
        self::assertSame(['archived', 'draft', 'published', 'published'], $statuses);
    }

    /**
     * Le jour où on regarde, un évènement se déroule : des séances la veille, le jour même et le
     * lendemain, dont une ouverte à toute heure de la journée.
     */
    public function testAnEventIsHappeningOnTheReferenceDay(): void
    {
        $this->api->anonymous()->get('/api/public/events/'.LiveEventFixtures::SLUG);
        self::assertStatus(200, $this->api);
        self::assertSame(['2027-03-19', '2027-03-20', '2027-03-21'], $this->api->json()['days']);

        foreach (['10:15', '12:00', '15:00', '19:00', '21:00', '23:00'] as $time) {
            $at = new \DateTimeImmutable('2027-03-20 '.$time, new \DateTimeZone('Europe/Paris'));
            $running = $this->api->em()->createQueryBuilder()->select('COUNT(s.id)')->from(Session::class, 's')
                ->where('s.startsAt <= :at AND s.endsAt > :at')->setParameter('at', $at->setTimezone(new \DateTimeZone('UTC')), 'datetimetz_immutable')
                ->getQuery()->getSingleScalarResult();
            self::assertGreaterThan(0, $running, $time);
        }
    }

    /**
     * Aucune donnée d'exemple impossible à saisir : dates, chevauchements et jauges sont respectés.
     */
    public function testTheScheduleObeysItsOwnRules(): void
    {
        $container = static::getContainer();
        $placement = Services::get($container, SessionPlacement::class);
        $reader = Services::get($container, ScheduleReader::class);
        foreach ($this->api->em()->getRepository(Event::class)->findAll() as $event) {
            foreach ($reader->slots($event) as $slot) {
                $placement->assertPeriod($event, $slot->startsAt, $slot->endsAt);
                self::assertSame([], $placement->conflicts($event, $slot->location, $slot->startsAt, $slot->endsAt, $slot->exclusive, $slot), $event->name.' / '.$slot->location->name);
            }
        }

        self::assertSame(0, $this->api->dbInt(
            "SELECT COUNT(*) FROM (SELECT s.id FROM session s JOIN registration r ON r.session_id = s.id AND r.status IN ('pending', 'confirmed')
             GROUP BY s.id, s.capacity HAVING SUM(r.party_size) > s.capacity) overbooked",
        ));
    }

    /**
     * EVT-10 : exactement un cas de chaque alerte dans tout le jeu, sur l'évènement à venir.
     */
    public function testExactlyOneAlertOfEachKind(): void
    {
        $codes = [];
        foreach (['festival-des-mondes-imaginaires', LiveEventFixtures::SLUG, 'nuit-du-conte', 'festival-des-mondes-imaginaires-precedent'] as $slug) {
            $id = $this->eventId($slug);
            $this->api->get('/api/events/'.$id.'/alerts');
            self::assertStatus(200, $this->api);
            $codes[$slug] = array_column($this->api->members(), 'code');
        }

        self::assertSame(['shift_understaffed', 'host_overlap'], $codes['festival-des-mondes-imaginaires']);
        unset($codes['festival-des-mondes-imaginaires']);
        self::assertSame([], array_merge(...array_values($codes)));
    }

    public function testProposalsInEveryState(): void
    {
        self::assertSame(
            'declined,placed,shortlisted,submitted,withdrawn',
            $this->api->dbString("SELECT string_agg(DISTINCT status, ',' ORDER BY status) FROM proposal"),
        );
    }

    /**
     * @return iterable<string, array{string, string, int}>
     */
    public static function whatEachRoleSees(): iterable
    {
        yield 'AD : lieux' => ['AD', '/api/venues', 2];
        yield 'GL : lieux' => ['GL', '/api/venues', 2];
        yield 'GE : évènements' => ['GE', '/api/events', 4];
        yield 'AN : séances animées' => ['AN', '/api/me/sessions', 4];
        yield 'AN : propositions' => ['AN', '/api/me/proposals', 2];
        yield 'BE : engagements' => ['BE', '/api/me/volunteering', 2];
        yield 'PA : inscriptions' => ['PA', '/api/me/registrations', 1];
        yield 'RE : évènements des équipes' => ['RE', '/api/me/volunteering', 0];
    }

    #[DataProvider('whatEachRoleSees')]
    public function testEveryRoleHasSomethingToDo(string $role, string $url, int $atLeast): void
    {
        $this->api->as($this->account($role))->get($url);
        self::assertStatus(200, $this->api);
        self::assertGreaterThanOrEqual($atLeast, \count($this->api->members()));
    }

    public function testATeamLeadSeesTodaysShifts(): void
    {
        $id = $this->eventId(LiveEventFixtures::SLUG);
        $this->api->as($this->account('RE'))->get('/api/events/'.$id.'/volunteer-shifts');
        self::assertStatus(200, $this->api);
        self::assertCount(7, $this->api->members());
    }

    public function testLegalPagesAreNotEmpty(): void
    {
        $this->api->anonymous()->get('/api/instance');
        self::assertSame('contact@demo.invalid', $this->api->json()['contactEmail']);
    }
}
