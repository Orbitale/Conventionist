<?php

declare(strict_types=1);

namespace App\Tests\Concurrency;

use App\Entity\Activity;
use App\Entity\Enum\ActivityType;
use App\Entity\Enum\LocationType;
use App\Entity\Event;
use App\Entity\Location;
use App\Entity\Session;
use App\Entity\TimeSlot;
use App\Entity\Venue;
use App\Tests\Concurrency\Task\SlotTask;
use PHPUnit\Framework\Attributes\Group;

/**
 * SEC-14, PROG-R2 : deux écritures simultanées et incompatibles du programme ne réussissent jamais
 * toutes les deux ; deux écritures compatibles réussissent toutes les deux.
 */
#[Group('concurrency')]
#[Group('slot-overlap')]
final class SlotOverlapTest extends ConcurrencyTestCase
{
    private const int ROUNDS = 5;

    private Event $event;

    /** @var array<string, string> */
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();
        $em = $this->em();
        $now = new \DateTimeImmutable('2027-03-20 10:00:00', new \DateTimeZone('UTC'));
        $venue = new Venue('Halle', '1 rue du Test', $now);
        $em->persist($venue);
        $floor = new Location($venue, LocationType::Floor, 'Étage');
        $room = new Location($venue, LocationType::Room, 'Salle');
        $room->parent = $floor;
        $booth = new Location($venue, LocationType::Booth, 'Stand');
        $booth->parent = $room;
        $other = new Location($venue, LocationType::Room, 'Autre salle');
        $other->parent = $floor;
        foreach (['floor' => $floor, 'room' => $room, 'booth' => $booth, 'other' => $other] as $name => $location) {
            $em->persist($location);
            $this->ids[$name] = $location->id->toRfc4122();
        }
        $this->event = new Event($venue, 'Festival', 'festival', new \DateTimeImmutable('2037-04-19T10:00:00+02:00'), new \DateTimeImmutable('2037-04-21T18:00:00+02:00'), 'Europe/Paris', $now);
        $em->persist($this->event);
        $activity = new Activity('Loto', ActivityType::Other, $now);
        $activity->organizerEvent = $this->event;
        $em->persist($activity);
        $this->ids['activity'] = $activity->id->toRfc4122();
        $em->flush();
    }

    /**
     * @param array<string, scalar|null> $arguments
     *
     * @return array{class-string<ConcurrentTask>, array<string, scalar|null>}
     */
    private function task(string $action, array $arguments): array
    {
        return [SlotTask::class, ['action' => $action, 'event' => $this->event->id->toRfc4122()] + $arguments];
    }

    /**
     * @return array{class-string<ConcurrentTask>, array<string, scalar|null>}
     */
    private function create(string $location, string $from, string $to, bool $exclusive = true): array
    {
        return $this->task('create', ['location' => $this->ids[$location], 'from' => '2037-04-19T'.$from.':00+02:00', 'to' => '2037-04-19T'.$to.':00+02:00', 'exclusive' => $exclusive]);
    }

    private function clearSchedule(): void
    {
        $this->connection()->executeStatement('DELETE FROM session');
        $this->connection()->executeStatement('DELETE FROM time_slot');
        $this->em()->clear();
    }

    private function slot(string $location, string $from, string $to): TimeSlot
    {
        $em = $this->em();
        $event = $em->find(Event::class, $this->event->id);
        $place = $em->find(Location::class, $this->ids[$location]);
        self::assertNotNull($event);
        self::assertNotNull($place);
        $slot = new TimeSlot($event, $place, new \DateTimeImmutable('2037-04-19T'.$from.':00+02:00'), new \DateTimeImmutable('2037-04-19T'.$to.':00+02:00'));
        $em->persist($slot);

        return $slot;
    }

    public function testOverlappingSlotsNeverBothSucceed(): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $this->clearSchedule();
            $results = $this->race([
                $this->create('room', '14:00', '16:00'),
                $this->create('room', '15:00', '17:00'),
                $this->create('booth', '14:30', '15:30'),
                $this->create('floor', '15:15', '15:20'),
            ]);
            $context = \sprintf('Tour %d : %s', $round, json_encode($results, \JSON_THROW_ON_ERROR));
            self::assertCount(1, self::succeeded($results), $context);
            self::assertSame(['slot_overlap', 'slot_overlap', 'slot_overlap'], self::refusals($results), $context);
            self::assertSame(1, $this->scalar('SELECT COUNT(*) FROM time_slot'));
        }
    }

    public function testCompatibleSlotsAllSucceed(): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $this->clearSchedule();
            $results = $this->race([
                $this->create('room', '14:00', '16:00', false),   // laisse ses stands libres
                $this->create('booth', '14:00', '16:00'),
                $this->create('other', '14:00', '16:00'),
                $this->create('room', '16:00', '18:00'),           // adjacent
            ]);
            self::assertCount(4, self::succeeded($results), \sprintf('Tour %d : %s', $round, json_encode($results, \JSON_THROW_ON_ERROR)));
        }
    }

    public function testASlotReceivesOneSessionOnly(): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $this->clearSchedule();
            $em = $this->em();
            $target = $this->slot('room', '14:00', '16:00');
            $from = $this->slot('other', '14:00', '16:00');
            $activity = $em->find(Activity::class, $this->ids['activity']);
            self::assertNotNull($activity);
            $session = new Session($from->event, $activity, 'Loto', ActivityType::Other, $from->startsAt, $from->endsAt, $from->location, $from->event->createdAt);
            $session->timeSlot = $from;
            $em->persist($session);
            $em->flush();
            $slotId = $target->id->toRfc4122();

            $results = $this->race([
                $this->task('place', ['slot' => $slotId, 'activity' => $this->ids['activity']]),
                $this->task('place', ['slot' => $slotId, 'activity' => $this->ids['activity']]),
                $this->task('move', ['slot' => $slotId, 'session' => $session->id->toRfc4122()]),
            ]);
            $context = \sprintf('Tour %d : %s', $round, json_encode($results, \JSON_THROW_ON_ERROR));
            self::assertCount(1, self::succeeded($results), $context);
            self::assertSame(['slot_filled', 'slot_filled'], self::refusals($results), $context);
            self::assertSame(1, $this->scalar('SELECT COUNT(*) FROM session WHERE time_slot_id = :slot', ['slot' => $slotId]), $context);
        }
    }
}
