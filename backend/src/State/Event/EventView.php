<?php

declare(strict_types=1);

namespace App\State\Event;

use App\ApiResource\Event\ChecklistItem;
use App\ApiResource\Event\EventContext;
use App\ApiResource\Event\EventDisplayedMaps;
use App\ApiResource\Event\EventForManager;
use App\ApiResource\Event\EventMember;
use App\ApiResource\Event\EventSummaryForManager;
use App\ApiResource\Event\PublicationChecklist;
use App\ApiResource\Event\PublicEvent;
use App\ApiResource\Event\PublicEventSummary;
use App\Domain\Event\EventLifecycle;
use App\Domain\Event\PublicationChecklistRule;
use App\Domain\Event\Slug;
use App\Domain\Schedule\EventDays;
use App\Entity\Enum\EventStatus;
use App\Entity\Enum\SessionStatus;
use App\Entity\Event;
use App\Entity\EventManager;
use App\Entity\EventMap;
use App\Entity\Session;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Vues d'un évènement, une par audience (SEC-05). Les instants sont rendus avec le décalage du
 * fuseau de l'évènement (RT-01).
 */
final readonly class EventView
{
    public function __construct(
        private EntityManagerInterface $em,
        private EventStats $stats,
        private EventAccess $access,
        private ClockInterface $clock,
    ) {
    }

    public static function at(?\DateTimeImmutable $instant, Event $event): ?\DateTimeImmutable
    {
        return $instant?->setTimezone(new \DateTimeZone($event->timezone));
    }

    public function isFinished(Event $event): bool
    {
        return EventLifecycle::isFinished($event->endsAt, $this->clock->now());
    }

    public function forManager(Event $event): EventForManager
    {
        return new EventForManager(
            id: $event->id,
            venueId: $event->venue->id,
            venueName: $event->venue->name,
            name: $event->name,
            slug: $event->slug,
            startsAt: $event->startsAt->setTimezone(new \DateTimeZone($event->timezone)),
            endsAt: $event->endsAt->setTimezone(new \DateTimeZone($event->timezone)),
            timezone: $event->timezone,
            status: $event->status,
            schedulePublished: $event->schedulePublished,
            finished: $this->isFinished($event),
            proposalsOpen: $event->proposalsOpen,
            registrationsOpen: $event->registrationsOpen,
            volunteerApplicationsOpen: $event->volunteerApplicationsOpen,
            hostsManageRegistrations: $event->hostsManageRegistrations,
            accountRequiredForRegistration: $event->accountRequiredForRegistration,
            version: $event->version,
            description: $event->description,
            ticketingUrl: $event->ticketingUrl,
            coverId: $event->cover?->id,
            contactEmail: $event->contactEmail,
            proposalsDeadline: self::at($event->proposalsDeadline, $event),
            registrationsOpenAt: self::at($event->registrationsOpenAt, $event),
            volunteerApplicationsDeadline: self::at($event->volunteerApplicationsDeadline, $event),
            maxConcurrentSeats: $event->maxConcurrentSeats,
            anonymizedAt: self::at($event->anonymizedAt, $event),
        );
    }

    /**
     * @param list<Event>             $events
     * @param array<string, int>|null $activeManagerCounts en supervision seulement (INST-06) : l'état d'un compte
     *                                                     n'est pas lisible d'un gestionnaire (annexe B)
     *
     * @return list<EventSummaryForManager>
     */
    public function summaries(array $events, ?array $activeManagerCounts = null): array
    {
        $pending = $this->stats->pending($events);

        return array_map(fn (Event $event): EventSummaryForManager => new EventSummaryForManager(
            id: $event->id,
            name: $event->name,
            slug: $event->slug,
            status: $event->status,
            schedulePublished: $event->schedulePublished,
            finished: $this->isFinished($event),
            startsAt: $event->startsAt->setTimezone(new \DateTimeZone($event->timezone)),
            endsAt: $event->endsAt->setTimezone(new \DateTimeZone($event->timezone)),
            timezone: $event->timezone,
            venueName: $event->venue->name,
            pendingProposals: $pending[$event->id->toRfc4122()]['pendingProposals'],
            pendingVolunteers: $pending[$event->id->toRfc4122()]['pendingVolunteers'],
            understaffedShifts: $pending[$event->id->toRfc4122()]['understaffedShifts'],
            openRequests: $pending[$event->id->toRfc4122()]['openRequests'],
            activeManagerCount: null === $activeManagerCounts ? null : $activeManagerCounts[$event->id->toRfc4122()] ?? 0,
        ), $events);
    }

    /**
     * Page publique (PUB-02) ou son aperçu (EVT-06). Les ouvertures sont **effectives** : réglage,
     * dates limites et fin de l'évènement pris en compte (EVT-05). Du lieu : nom, adresse, ville et
     * accès seulement — jamais ses coordonnées ni ses gestionnaires.
     */
    public function public(Event $event): PublicEvent
    {
        $now = $this->clock->now();
        $venue = $event->venue;

        return new PublicEvent(
            id: $event->id,
            slug: $event->slug,
            name: $event->name,
            startsAt: $event->startsAt->setTimezone(new \DateTimeZone($event->timezone)),
            endsAt: $event->endsAt->setTimezone(new \DateTimeZone($event->timezone)),
            timezone: $event->timezone,
            finished: $this->isFinished($event),
            days: EventDays::days($event->startsAt, $event->endsAt, $event->timezone),
            venueName: $venue->name,
            venueAddress: $venue->address,
            schedulePublished: $event->schedulePublished,
            proposalsOpen: EventLifecycle::isOpenUntil($event->proposalsOpen, $event->proposalsDeadline, $event->endsAt, $now),
            registrationsOpen: EventLifecycle::isOpenFrom($event->registrationsOpen, $event->registrationsOpenAt, $event->endsAt, $now),
            volunteerApplicationsOpen: EventLifecycle::isOpenUntil($event->volunteerApplicationsOpen, $event->volunteerApplicationsDeadline, $event->endsAt, $now),
            accountRequiredForRegistration: $event->accountRequiredForRegistration,
            description: $event->description,
            venueCity: $venue->city,
            venueAccessInfo: $venue->accessInfo,
            venueAccessibilityInfo: $venue->accessibilityInfo,
            contactEmail: $event->contactEmail,
            ticketingUrl: $event->ticketingUrl,
            coverId: $event->cover?->id,
        );
    }

    public function publicSummary(Event $event): PublicEventSummary
    {
        $now = $this->clock->now();

        return new PublicEventSummary(
            id: $event->id,
            slug: $event->slug,
            name: $event->name,
            startsAt: $event->startsAt->setTimezone(new \DateTimeZone($event->timezone)),
            endsAt: $event->endsAt->setTimezone(new \DateTimeZone($event->timezone)),
            timezone: $event->timezone,
            finished: $this->isFinished($event),
            venueName: $event->venue->name,
            proposalsOpen: EventLifecycle::isOpenUntil($event->proposalsOpen, $event->proposalsDeadline, $event->endsAt, $now),
            volunteerApplicationsOpen: EventLifecycle::isOpenUntil($event->volunteerApplicationsOpen, $event->volunteerApplicationsDeadline, $event->endsAt, $now),
            summary: Slug::summary($event->description),
            venueCity: $event->venue->city,
            coverId: $event->cover?->id,
        );
    }

    /**
     * Nom, dates et rôles **propres** du compte (CPT-07, SEC-25). Un super-administrateur sans
     * lien n'a aucun rôle : la liste est vide.
     */
    public function context(Event $event, User $user): EventContext
    {
        return new EventContext(
            id: $event->id,
            name: $event->name,
            slug: $event->slug,
            timezone: $event->timezone,
            startsAt: $event->startsAt->setTimezone(new \DateTimeZone($event->timezone)),
            endsAt: $event->endsAt->setTimezone(new \DateTimeZone($event->timezone)),
            status: $event->status,
            schedulePublished: $event->schedulePublished,
            available: EventLifecycle::isPublic($event->status),
            roles: $this->access->roles($event, $user),
        );
    }

    public function member(EventManager $manager): EventMember
    {
        return new EventMember(
            id: $manager->id,
            userId: $manager->user->getId(),
            displayName: $manager->user->getDisplayName(),
            email: $manager->user->getEmail(),
            addedAt: $manager->addedAt->setTimezone(new \DateTimeZone($manager->event->timezone)),
        );
    }

    /**
     * Plans affichés, dans l'ordre choisi (EVT-07).
     *
     * @return list<EventMap>
     */
    public function displayedMapRows(Event $event): array
    {
        /** @var list<EventMap> $rows */
        $rows = $this->em->createQueryBuilder()
            ->select('em', 'm')->from(EventMap::class, 'em')->join('em.map', 'm')
            ->where('em.event = :event')->setParameter('event', $event)
            ->orderBy('em.position', 'ASC')->addOrderBy('em.id', 'ASC')
            ->getQuery()->getResult();

        return $rows;
    }

    public function displayedMaps(Event $event): EventDisplayedMaps
    {
        return new EventDisplayedMaps($event->id, array_map(static fn (EventMap $row): Uuid => $row->map->id, $this->displayedMapRows($event)), $event->version);
    }

    /**
     * EVT-04, SEC-25 : l'adresse publique n'est réservée qu'à la publication.
     *
     * @param string|null $slug adresse à tester ; nul : celle de l'évènement
     */
    public function slugAvailable(Event $event, ?string $slug = null): bool
    {
        return 0 === (int) $this->em->createQuery(\sprintf('SELECT COUNT(e.id) FROM %s e WHERE e.slug = :slug AND e.status = :published AND e <> :event', Event::class))
            ->setParameters(['slug' => $slug ?? $event->slug, 'published' => EventStatus::Published, 'event' => $event])
            ->getSingleScalarResult();
    }

    public function visiblePlannedSessions(Event $event): int
    {
        return (int) $this->em->createQuery(\sprintf('SELECT COUNT(s.id) FROM %s s WHERE s.event = :event AND s.status = :planned AND s.visible = true', Session::class))
            ->setParameters(['event' => $event, 'planned' => SessionStatus::Planned])
            ->getSingleScalarResult();
    }

    /**
     * @return array<string, bool>
     */
    public function eventItems(Event $event): array
    {
        return PublicationChecklistRule::eventItems(true, $event->startsAt, $event->endsAt, $event->description, $this->slugAvailable($event));
    }

    /**
     * @return array<string, bool>
     */
    public function scheduleItems(Event $event): array
    {
        return PublicationChecklistRule::scheduleItems($this->visiblePlannedSessions($event));
    }

    /**
     * @param array<string, bool> $codes
     *
     * @return list<ChecklistItem>
     */
    private static function items(array $codes): array
    {
        $items = [];
        foreach ($codes as $code => $ok) {
            $items[] = new ChecklistItem($code, $ok);
        }

        return $items;
    }

    public function checklist(Event $event): PublicationChecklist
    {
        return new PublicationChecklist(
            eventItems: self::items($this->eventItems($event)),
            scheduleItems: self::items($this->scheduleItems($event)),
            registrationCount: $this->stats->activeRegistrations($event),
            volunteerCount: $this->stats->activeVolunteers($event),
        );
    }
}
