<?php

declare(strict_types=1);

namespace App\Tests\Schedule;

use App\DataFixtures\AccountFixtures;
use App\DataFixtures\DemoAccounts;
use App\DataFixtures\EventFixtures;
use App\DataFixtures\ReferenceDate;
use App\DataFixtures\ScheduleFixtures;
use App\DataFixtures\VenueFixtures;
use App\Domain\File\FileStorage;
use App\Entity\Event;
use App\Entity\User;
use App\State\Schedule\ScheduleReader;
use App\State\Schedule\SessionPlacement;
use App\Tests\Security\Tooling\ApiTestCase;
use App\Tests\Security\Tooling\Services;
use Doctrine\Common\DataFixtures\Executor\ORMExecutor;
use Doctrine\Common\DataFixtures\Loader;

/**
 * DEMO-01 : les évènements d'exemple et leur programme se chargent, respectent les règles du
 * programme et contiennent exactement une alerte `host_overlap`.
 */
final class ScheduleFixturesTest extends ApiTestCase
{
    private function account(string $role): User
    {
        $user = $this->api->em()->getRepository(User::class)->findOneBy(['email' => DemoAccounts::email($role)]);
        self::assertInstanceOf(User::class, $user);

        return $user;
    }

    public function testFixturesGiveAPublishedADraftAndAnArchivedEvent(): void
    {
        $container = static::getContainer();
        $loader = new Loader();
        $loader->addFixture(Services::get($container, AccountFixtures::class));
        $loader->addFixture(Services::get($container, VenueFixtures::class));
        // La date de référence suit l'horloge du test, pas le jour où il tourne.
        $reference = new ReferenceDate(substr(self::NOW, 0, 10));
        $loader->addFixture(new EventFixtures($reference, Services::get($container, FileStorage::class)));
        $loader->addFixture(new ScheduleFixtures($reference));
        new ORMExecutor($this->api->em())->execute($loader->getFixtures(), true);
        $this->api->em()->clear();

        $this->api->as($this->account('GE'))->get('/api/events');
        self::assertStatus(200, $this->api);
        $events = array_column($this->api->members(), null, 'slug');
        self::assertSame(['published', 'draft', 'archived'], [$events['festival-des-mondes-imaginaires']['status'], $events['nuit-du-conte']['status'], $events['festival-des-mondes-imaginaires-precedent']['status']]);
        $id = $events['festival-des-mondes-imaginaires']['id'];
        self::assertIsString($id);

        // Les règles du programme sont respectées : aucune donnée d'exemple impossible à saisir.
        $event = $this->api->em()->find(Event::class, $id);
        self::assertInstanceOf(Event::class, $event);
        $placement = Services::get($container, SessionPlacement::class);
        $slots = Services::get($container, ScheduleReader::class)->slots($event);
        self::assertCount(16, $slots);
        foreach ($slots as $slot) {
            $placement->assertPeriod($event, $slot->startsAt, $slot->endsAt);
            self::assertSame([], $placement->conflicts($event, $slot->location, $slot->startsAt, $slot->endsAt, $slot->exclusive, $slot), $slot->location->name);
        }

        $this->api->get('/api/events/'.$id.'/alerts');
        self::assertSame(['host_overlap'], array_column($this->api->members(), 'code'));

        // Public : trois jours, la nocturne au jour de son début, la clôture pas encore montrée.
        $this->api->anonymous()->get('/api/public/events/festival-des-mondes-imaginaires');
        self::assertStatus(200, $this->api);
        $days = $this->api->json()['days'];
        self::assertIsArray($days);
        self::assertCount(3, $days);
        $titles = [];
        foreach ($days as $day) {
            self::assertIsString($day);
            $this->api->get('/api/public/events/festival-des-mondes-imaginaires/sessions?day='.$day);
            $titles[] = array_column($this->api->members(), 'title');
        }
        self::assertSame([6, 4, 1], array_map(\count(...), $titles));
        self::assertContains('Nocturne : loups-garous', $titles[0]);
        self::assertSame(['Atelier peinture de figurines'], $titles[2]);
        $this->api->get('/api/public/events/nuit-du-conte');
        self::assertStatus(404, $this->api);

        $this->api->as($this->account('AN'))->get('/api/me/sessions');
        self::assertCount(3, $this->api->members());
    }
}
