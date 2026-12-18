<?php

declare(strict_types=1);

namespace App\Tests\Concurrency;

use App\Entity\Activity;
use App\Entity\Enum\ActivityType;
use App\Entity\Enum\EventStatus;
use App\Entity\Enum\LocationType;
use App\Entity\Enum\SessionAccess;
use App\Entity\Event;
use App\Entity\Location;
use App\Entity\Session;
use App\Entity\TimeSlot;
use App\Entity\User;
use App\Entity\Venue;
use App\Tests\Concurrency\Task\RegistrationTask;

/**
 * Un évènement publié, ouvert aux inscriptions, et de quoi y créer séances et comptes.
 */
abstract class RegistrationConcurrencyTestCase extends ConcurrencyTestCase
{
    private Event $event;
    private Activity $activity;
    private Location $location;
    private \DateTimeImmutable $now;
    private int $hours = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = new \DateTimeImmutable('-1 day', new \DateTimeZone('UTC'));
        $venue = new Venue('Halle', '1 rue du Test', $this->now);
        $floor = new Location($venue, LocationType::Floor, 'Étage');
        $this->location = new Location($venue, LocationType::Room, 'Salle');
        $this->location->parent = $floor;
        $this->event = new Event($venue, 'Festival', 'festival', $this->start(), $this->start()->modify('+3 days'), 'Europe/Paris', $this->now);
        $this->event->status = EventStatus::Published;
        $this->event->schedulePublished = true;
        $this->event->registrationsOpen = true;
        $this->event->maxConcurrentSeats = 4;
        $this->activity = new Activity('Jeu', ActivityType::BoardGame, $this->now);
        $this->activity->organizerEvent = $this->event;
        foreach ([$venue, $floor, $this->location, $this->event, $this->activity] as $object) {
            $this->em()->persist($object);
        }
        $this->em()->flush();
    }

    /**
     * Séance inscriptible ; chaque nouvelle séance suit la précédente, sauf `sameTime`.
     */
    protected function session(int $capacity, bool $sameTime = false): string
    {
        $em = $this->em();
        $event = $em->find(Event::class, $this->event->id);
        $activity = $em->find(Activity::class, $this->activity->id);
        $location = $em->find(Location::class, $this->location->id);
        self::assertNotNull($event);
        self::assertNotNull($activity);
        self::assertNotNull($location);
        $startsAt = $this->start()->modify('+'.($sameTime ? 0 : ++$this->hours).' hours');
        $session = new Session($event, $activity, 'Jeu', ActivityType::BoardGame, $startsAt, $startsAt->modify('+1 hour'), $location, $this->now);
        $slot = new TimeSlot($event, $location, $startsAt, $session->endsAt);
        $slot->exclusive = false;
        $em->persist($slot);
        $session->timeSlot = $slot;
        $session->access = SessionAccess::Registration;
        $session->registrationsOpen = true;
        $session->visible = true;
        $session->capacity = $capacity;
        $session->maxGroupSize = 4;
        $em->persist($session);
        $em->flush();

        return $session->id->toRfc4122();
    }

    protected function account(string $email): string
    {
        $user = new User($email, 'Personne', 'fr', $this->now);
        $user->setPassword('not-a-usable-hash');
        $user->markVerified($this->now);
        $this->em()->persist($user);
        $this->em()->flush();

        return $user->getId()->toRfc4122();
    }

    /**
     * @return list<string>
     */
    protected function accounts(int $count, string $prefix = 'personne'): array
    {
        $ids = [];
        for ($i = 0; $i < $count; ++$i) {
            $ids[] = $this->account($prefix.$i.'@example.test');
        }

        return $ids;
    }

    /**
     * @return array{class-string<RegistrationTask>, array<string, scalar|null>}
     */
    protected static function registering(string $session, string $user, int $size = 1): array
    {
        return [RegistrationTask::class, ['action' => 'account', 'session' => $session, 'user' => $user, 'size' => $size]];
    }

    protected function seats(string $session): int
    {
        return $this->scalar("SELECT COALESCE(SUM(party_size), 0) FROM registration WHERE session_id = :id AND status IN ('confirmed', 'pending')", ['id' => $session]);
    }

    private function start(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('+30 days 10:00', new \DateTimeZone('UTC'));
    }
}
