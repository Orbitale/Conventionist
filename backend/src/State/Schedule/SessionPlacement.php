<?php

declare(strict_types=1);

namespace App\State\Schedule;

use App\Domain\Event\EventLifecycle;
use App\Domain\Schedule\OverlapRule;
use App\Domain\Schedule\Seats;
use App\Domain\Schedule\SlotSpan;
use App\Entity\Activity;
use App\Entity\ActivityHost;
use App\Entity\Enum\SessionStatus;
use App\Entity\Event;
use App\Entity\Location;
use App\Entity\Proposal;
use App\Entity\Session;
use App\Entity\SessionHost;
use App\Entity\TimeSlot;
use App\Security\Http\ApiProblemException;
use App\Security\Http\Violations;
use App\State\Event\Api;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * **Service de placement** du programme (PROG-R2, PROG-R5, PROG-R6, SEC-14) — API interne offerte
 * à C3b (`placeProposal`) et à quiconque crée un créneau ou une séance :
 *
 *     Api::transaction($em, function () use (...) {
 *         $this->placement->lock($event);                      // sérialise le programme de l'évènement
 *         $slot = $this->placement->createSlot($event, $location, $startsAt, $endsAt);   // plage libre
 *         return $this->placement->place($slot, $activity, $proposal);                   // copie figée
 *     });
 *
 * Toutes les méthodes d'écriture s'appellent **dans une transaction ouverte par l'appelant** et
 * posent un verrou de ligne sur l'évènement : deux placements concurrents en conflit ne peuvent
 * pas réussir tous les deux. Refus : 409 `slot_overlap`, `slot_filled`, `session_started`,
 * `invalid_state` ; 422 sur `locationId`, `startsAt`, `endsAt`.
 */
final readonly class SessionPlacement
{
    public function __construct(
        private EntityManagerInterface $em,
        private ScheduleReader $reader,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Verrou de ligne sur l'évènement (SELECT … FOR UPDATE), puis **relecture** de l'évènement : à
     * prendre avant toute lecture servant à décider d'un placement, et avant de modifier `$event`
     * (la relecture écraserait la modification). Dates, lieu et état sont ceux que voit la base une
     * fois le verrou obtenu. Un second appel dans la même transaction ne coûte qu'une relecture.
     *
     * Un évènement archivé entre-temps est en lecture seule (EVT-11) : 404, comme le voter.
     */
    public function lock(Event $event, bool $archivedToo = false): void
    {
        if (!$this->em->getConnection()->isTransactionActive()) {
            throw new \LogicException('SessionPlacement s\'utilise dans une transaction (Api::transaction).');
        }
        $this->reread($event, 'event');
        if (!$archivedToo && EventLifecycle::isReadOnly($event->status)) {
            throw Api::notFound();
        }
    }

    /**
     * Verrou de ligne sur la séance, après celui de son évènement : la jauge et les places prises
     * se décident sous ce verrou (SEC-14), que prennent aussi les inscriptions (C3b).
     */
    public function lockSession(Session $session): void
    {
        $this->lock($session->event);
        $this->reread($session, 'session');
    }

    /**
     * Créneau tel qu'il est une fois le verrou de l'évènement obtenu ; 404 s'il a été supprimé.
     */
    public function lockSlot(TimeSlot $slot): void
    {
        $this->lock($slot->event);
        $this->reread($slot, 'time_slot');
    }

    /**
     * Activité de l'organisation : une modification et un placement simultanés se suivent, la copie
     * figée est toujours complète.
     */
    public function lockOrganizationActivity(Activity $activity): void
    {
        $this->lock($activity->organizerEvent ?? throw Api::notFound());
        $this->reread($activity, 'activity');
    }

    private function reread(Activity|Event|Session|TimeSlot $entity, string $table): void
    {
        if (false === $this->em->getConnection()->fetchOne(\sprintf('SELECT id FROM %s WHERE id = :id FOR UPDATE', $table), ['id' => $entity->id->toRfc4122()])) {
            throw Api::notFound();
        }
        $this->em->refresh($entity);
    }

    /**
     * Crée un créneau après contrôle : emplacement actif du lieu de l'évènement (SEC-07), période
     * positive incluse dans l'évènement (PROG-R3), aucun chevauchement (PROG-R2).
     */
    public function createSlot(Event $event, Location $location, \DateTimeImmutable $startsAt, \DateTimeImmutable $endsAt, bool $exclusive = true, bool $proposable = false, ?string $equipment = null): TimeSlot
    {
        $this->lock($event);
        $this->assertPeriod($event, $startsAt, $endsAt);
        $this->assertLocation($event, $location);
        $this->assertFree($event, $location, $startsAt, $endsAt, $exclusive);

        $slot = new TimeSlot($event, $location, $startsAt, $endsAt);
        $slot->exclusive = $exclusive;
        $slot->proposable = $proposable;
        $slot->equipment = $equipment;
        $this->em->persist($slot);
        $this->em->flush();

        return $slot;
    }

    /**
     * PROG-R3 : 422 sur `endsAt` (durée non positive) ou sur la borne qui sort de l'évènement.
     */
    public function assertPeriod(Event $event, \DateTimeImmutable $startsAt, \DateTimeImmutable $endsAt): void
    {
        if ($endsAt <= $startsAt) {
            Violations::fail(['endsAt' => 'range.invalid']);
        }
        $errors = [];
        if ($startsAt < $event->startsAt) {
            $errors['startsAt'] = 'slot.outside_event';
        }
        if ($endsAt > $event->endsAt) {
            $errors['endsAt'] = 'slot.outside_event';
        }
        if ([] !== $errors) {
            Violations::fail($errors);
        }
    }

    /**
     * SEC-07 : l'emplacement appartient au lieu de l'évènement et est actif ; sinon 422 sur
     * `locationId` (même réponse qu'il existe ailleurs ou pas du tout).
     */
    public function assertLocation(Event $event, ?Location $location, bool $mustBeActive = true): Location
    {
        if (null === $location || !$location->venue->id->equals($event->venue->id)) {
            Violations::fail(['locationId' => 'location.unknown']);
        }
        if ($mustBeActive && !$location->active) {
            Violations::fail(['locationId' => 'location.inactive']);
        }

        return $location;
    }

    /**
     * Créneaux de l'évènement en conflit avec la période sur cet emplacement (PROG-R2).
     *
     * @return list<TimeSlot>
     */
    public function conflicts(Event $event, Location $location, \DateTimeImmutable $startsAt, \DateTimeImmutable $endsAt, bool $exclusive, ?TimeSlot $ignore = null): array
    {
        $candidate = new SlotSpan($ignore?->id->toRfc4122() ?? 'new', $this->reader->path($location), $startsAt, $endsAt, $exclusive);
        $conflicts = [];
        foreach ($this->reader->slots($event, $startsAt, $endsAt) as $slot) {
            if (null !== $ignore && $slot->id->equals($ignore->id)) {
                continue;
            }
            if (OverlapRule::overlaps($candidate, $this->reader->span($slot))) {
                $conflicts[] = $slot;
            }
        }

        return $conflicts;
    }

    /**
     * @throws ApiProblemException 409 `slot_overlap` avec les créneaux en conflit
     */
    public function assertFree(Event $event, Location $location, \DateTimeImmutable $startsAt, \DateTimeImmutable $endsAt, bool $exclusive, ?TimeSlot $ignore = null): void
    {
        $conflicts = $this->conflicts($event, $location, $startsAt, $endsAt, $exclusive, $ignore);
        if ([] !== $conflicts) {
            throw self::overlap($event, $conflicts);
        }
    }

    /**
     * @param list<TimeSlot> $conflicts
     */
    public static function overlap(Event $event, array $conflicts): ApiProblemException
    {
        $zone = new \DateTimeZone($event->timezone);

        return ApiProblemException::conflict('slot_overlap', 'Ce créneau en chevauche un autre.', ['conflicts' => array_map(static fn (TimeSlot $slot): array => [
            'id' => $slot->id->toRfc4122(),
            'locationId' => $slot->location->id->toRfc4122(),
            'startsAt' => $slot->startsAt->setTimezone($zone)->format(\DATE_ATOM),
            'endsAt' => $slot->endsAt->setTimezone($zone)->format(\DATE_ATOM),
        ], \array_slice($conflicts, 0, 50))]);
    }

    /**
     * Place une activité sur un créneau vide : crée la séance avec la **copie figée** des champs
     * publics de l'activité et de ses animateurs (PROG-R6, PROP-14) et les réglages de création de
     * PROG-06 (visible, sur inscription, inscriptions fermées, jauge = effectif maximal conseillé).
     *
     * L'appelant a vérifié ses droits sur le créneau et sur l'activité (ou la proposition), et que
     * l'activité peut être placée dans cet évènement.
     *
     * @throws ApiProblemException 409 `slot_filled` si le créneau porte déjà une séance planifiée
     */
    public function place(TimeSlot $slot, Activity $activity, ?Proposal $proposal = null): Session
    {
        $this->lockSlot($slot);
        $event = $slot->event;
        $this->assertEmpty($slot);

        $session = new Session($event, $activity, $activity->name, $activity->type, $slot->startsAt, $slot->endsAt, $slot->location, $this->clock->now());
        $session->timeSlot = $slot;
        $session->proposal = $proposal;
        $session->description = $activity->description;
        $session->audience = $activity->audience;
        $session->capacity = $activity->maxParticipants;
        $session->maxGroupSize = Seats::groupSize(Seats::DEFAULT_GROUP_SIZE, $session->capacity);
        $this->em->persist($session);

        $position = 0;
        if (null !== $activity->hostDisplayName && '' !== trim($activity->hostDisplayName)) {
            $host = new SessionHost($session, $activity->hostDisplayName);
            $host->position = $position++;
            $this->em->persist($host);
        }
        foreach ($this->em->getRepository(ActivityHost::class)->findBy(['activity' => $activity], ['addedAt' => 'ASC', 'id' => 'ASC']) as $activityHost) {
            if ($activityHost->user->isDeleted()) {
                continue;
            }
            $host = new SessionHost($session, $activityHost->user->getDisplayName());
            $host->user = $activityHost->user;
            $host->position = $position++;
            $this->em->persist($host);
        }
        $this->em->flush();

        return $session;
    }

    /**
     * Déplace une séance planifiée vers un autre créneau vide du même évènement ; ses inscriptions
     * sont conservées (PROG-08, PROG-R5).
     *
     * @throws ApiProblemException 409 `invalid_state` (séance annulée), `session_started`, `slot_filled`
     */
    public function move(Session $session, TimeSlot $target): void
    {
        $this->lockSession($session);
        $this->assertMovable($session);
        $this->reread($target, 'time_slot');
        if (!$target->event->id->equals($session->event->id)) {
            Violations::fail(['timeSlotId' => 'time_slot.unknown']);
        }
        if (null !== $session->timeSlot && $session->timeSlot->id->equals($target->id)) {
            return;
        }
        $this->assertEmpty($target);

        $session->timeSlot = $target;
        $session->startsAt = $target->startsAt;
        $session->endsAt = $target->endsAt;
        $session->location = $target->location;
        $this->em->flush();
    }

    /**
     * Aligne la séance d'un créneau dont l'horaire ou l'emplacement vient de changer (PROG-04).
     */
    public function follow(Session $session, TimeSlot $slot): void
    {
        $session->startsAt = $slot->startsAt;
        $session->endsAt = $slot->endsAt;
        $session->location = $slot->location;
    }

    /**
     * PROG-R5 : une séance annulée, commencée ou passée n'est ni déplaçable ni annulable.
     */
    public function assertMovable(Session $session): void
    {
        if (SessionStatus::Planned !== $session->status) {
            throw ApiProblemException::conflict('invalid_state', 'La séance est annulée.');
        }
        if (Seats::hasStarted($session->startsAt, $this->clock->now())) {
            throw ApiProblemException::conflict('session_started', 'La séance a commencé ou est passée.');
        }
    }

    /**
     * @throws ApiProblemException 409 `slot_filled`
     */
    public function assertEmpty(TimeSlot $slot): void
    {
        if (null !== $this->reader->plannedSession($slot)) {
            throw ApiProblemException::conflict('slot_filled', 'Ce créneau porte déjà une séance.');
        }
    }
}
