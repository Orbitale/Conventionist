<?php

declare(strict_types=1);

namespace App\Tests\Volunteer;

use App\DataFixtures\AccountFixtures;
use App\DataFixtures\DemoAccounts;
use App\DataFixtures\EventFixtures;
use App\DataFixtures\ReferenceDate;
use App\DataFixtures\ScheduleFixtures;
use App\DataFixtures\VenueFixtures;
use App\DataFixtures\VolunteerFixtures;
use App\Domain\File\FileStorage;
use App\Domain\Volunteer\Coverage;
use App\Domain\Volunteer\Period;
use App\Entity\User;
use App\Entity\VolunteerShift;
use App\State\Volunteer\VolunteerReader;
use App\Tests\Security\Tooling\ApiTestCase;
use App\Tests\Security\Tooling\Services;
use Doctrine\Common\DataFixtures\Executor\ORMExecutor;
use Doctrine\Common\DataFixtures\Loader;

/**
 * Données d'exemple du bénévolat (DEMO-01) : table de couverture attendue, une seule alerte.
 */
final class VolunteerFixturesTest extends ApiTestCase
{
    private function account(string $role): User
    {
        $user = $this->api->em()->getRepository(User::class)->findOneBy(['email' => DemoAccounts::email($role)]);
        self::assertInstanceOf(User::class, $user);

        return $user;
    }

    private function countRows(string $role, string $url): int
    {
        $this->api->as($this->account($role))->get($url);

        return \count($this->api->members());
    }

    public function testCoverageTableAndSingleAlert(): void
    {
        $container = static::getContainer();
        $reference = new ReferenceDate(substr(self::NOW, 0, 10));
        $loader = new Loader();
        $loader->addFixture(Services::get($container, AccountFixtures::class));
        $loader->addFixture(Services::get($container, VenueFixtures::class));
        $loader->addFixture(new EventFixtures($reference, Services::get($container, FileStorage::class)));
        $loader->addFixture(new ScheduleFixtures($reference));
        $loader->addFixture($fixtures = new VolunteerFixtures($reference));
        new ORMExecutor($this->api->em())->execute($loader->getFixtures(), true);

        $reader = Services::get($container, VolunteerReader::class);
        $periods = [];
        foreach (VolunteerFixtures::COVERAGE as $code => [$needed, $filled, $status]) {
            $shift = $fixtures->getReference(VolunteerFixtures::shift($code), VolunteerShift::class);
            $shift = $this->api->em()->find(VolunteerShift::class, $shift->id);
            self::assertNotNull($shift);
            self::assertSame([$needed, $filled, $status], [$shift->minVolunteers, $reader->filled([$shift])[$shift->id->toRfc4122()] ?? 0, Coverage::status($shift->minVolunteers, $shift->maxVolunteers, $filled)], $code);
            foreach ($reader->activeAssignments($shift) as $assignment) {
                foreach ($periods[$assignment->volunteer->name] ?? [] as [$from, $to]) {
                    self::assertFalse(Period::overlaps($from, $to, $shift->startsAt, $shift->endsAt), $assignment->volunteer->name.' : '.$code);
                }
                $periods[$assignment->volunteer->name][] = [$shift->startsAt, $shift->endsAt];
            }
        }

        $this->api->as($this->account('GE'))->get('/api/events');
        $events = array_column($this->api->members(), 'id', 'slug');
        self::assertIsString($id = $events['festival-des-mondes-imaginaires']);
        $this->api->get('/api/events/'.$id.'/alerts');
        self::assertSame(['shift_understaffed', 'host_overlap'], array_column($this->api->members(), 'code'));
        $this->api->get('/api/events/'.$id.'/volunteer-coverage');
        self::assertEquals(4, $this->api->json()['hoursToFill']);
        self::assertSame([4, 1], [$this->countRows('RE', '/api/events/'.$id.'/volunteer-shifts'), $this->countRows('BE', '/api/me/volunteering')]);
    }
}
