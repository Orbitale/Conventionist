<?php

declare(strict_types=1);

namespace App\State\Schedule;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\Pagination;
use ApiPlatform\State\ProviderInterface;
use App\ApiResource\Schedule\MyScheduleItem;
use App\Domain\Event\Audit\EventAudit;
use App\Domain\Event\EventLifecycle;
use App\Domain\Schedule\CsvCell;
use App\Domain\Schedule\EventDays;
use App\Entity\Activity;
use App\Entity\Enum\ActivityType;
use App\Entity\Enum\EventStatus;
use App\Entity\Enum\SessionAccess;
use App\Entity\Enum\SessionStatus;
use App\Entity\Event;
use App\Entity\Location;
use App\Entity\Session;
use App\Entity\SessionHost;
use App\Entity\TimeSlot;
use App\Security\Http\Strict;
use App\Security\Http\Violations;
use App\Security\RateLimit\RateLimitGuard;
use App\Security\Session\CurrentSession;
use App\State\Event\Api;
use App\State\Event\WriteTarget;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lectures du programme (27 opérations du domaine Schedule, aiguillées par `operationId`) et cible
 * des écritures. Le droit sur l'objet de l'URL est vérifié avant par le voter. Lectures publiques
 * (SEC-25, EVT-14) : évènement publié **et** programme publié **et** séance visible, sinon 404 pour
 * tout le monde, gestionnaires compris.
 *
 * @implements ProviderInterface<object>
 */
final readonly class ScheduleProvider implements ProviderInterface
{
    /** PUB-03 : lecture non paginée, bornée (exception à RT-08). */
    public const int DAY_LIMIT = 500;
    public const int EXPORT_LIMIT = 5000;

    /**
     * @param iterable<MyScheduleContributor> $contributors
     */
    public function __construct(
        private EntityManagerInterface $em,
        private ScheduleReader $reader,
        private ScheduleView $view,
        private CurrentSession $session,
        private Pagination $pagination,
        private ClockInterface $clock,
        private RateLimitGuard $rateLimit,
        private EventAudit $audit,
        #[AutowireIterator('app.my_schedule_contributor')]
        private iterable $contributors,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): object|array
    {
        $id = Api::operationId($operation);
        $target = $uriVariables['id'] ?? null;

        return match ($id) {
            // Gestionnaires : planning et séances d'un évènement.
            'listEventTimeSlots' => $this->timeSlots($this->find(Event::class, $target), $context),
            'getTimeSlot' => $this->view->slot($this->find(TimeSlot::class, $target)),
            'listEventSessions' => Api::page($this->eventSessions($this->find(Event::class, $target), $context), $this->view->sessionsForManager(...), $this->pagination, $operation, $context),
            'exportEventSchedule' => $this->export($this->find(Event::class, $target), $context),
            'listOrganizationActivities' => Api::page($this->organizationActivities($this->find(Event::class, $target)), fn (array $activities): array => array_map($this->view->activity(...), $activities), $this->pagination, $operation, $context),
            'getSession' => $this->view->sessionForManager($this->find(Session::class, $target)),
            'getSessionChangeImpact' => $this->view->impact($this->find(Session::class, $target)),
            // Animateur.
            'getSessionForHost' => $this->view->sessionsForHost([$this->find(Session::class, $target)])[0],
            'listMySessions' => Api::page($this->mySessions($context), $this->view->sessionsForHost(...), $this->pagination, $operation, $context),
            'listMySchedule' => Api::page($this->mySchedule($context), static fn (array $items): array => $items, $this->pagination, $operation, $context),
            // Public.
            'listPublicEventSessions' => $this->publicDay($this->publicEvent($uriVariables['slug'] ?? null), $context),
            'listPublicLocationSessions' => $this->publicLocationSessions($this->publicEvent($uriVariables['slug'] ?? null), $uriVariables['locationId'] ?? null),
            'listPublicEventLocations' => $this->publicLocations($this->publicEvent($uriVariables['slug'] ?? null)),
            'getPublicSession' => $this->publicSession($target),
            // Écritures : la cible existe (le voter l'a résolue), le processor la recharge.
            'createTimeSlot', 'createTimeSlotBatch', 'openRegistrationsForSessions' => new WriteTarget($this->find(Event::class, $target)->id->toRfc4122()),
            'updateTimeSlot', 'deleteTimeSlot', 'createOrganizationSession', 'placeOrganizationActivity' => new WriteTarget($this->find(TimeSlot::class, $target)->id->toRfc4122()),
            'updateOrganizationActivity', 'deleteOrganizationActivity' => new WriteTarget($this->find(Activity::class, $target)->id->toRfc4122()),
            default => new WriteTarget($this->find(Session::class, $target)->id->toRfc4122()),
        };
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function find(string $class, mixed $id): object
    {
        return $this->em->find($class, Api::uuid($id) ?? throw Api::notFound()) ?? throw Api::notFound();
    }

    /**
     * Jour demandé, dans le fuseau de l'évènement (PROG-R4) : bornes en instants.
     *
     * @param array<string, mixed> $context
     *
     * @return array{\DateTimeImmutable, \DateTimeImmutable}|null
     */
    private function dayBounds(Event $event, array $context, bool $required): ?array
    {
        $day = Api::request($context)->query->get('day');
        if (null === $day || '' === $day) {
            if ($required) {
                Violations::fail(['day' => 'day.required']);
            }

            return null;
        }
        if (!EventDays::isValidDay($day)) {
            Violations::fail(['day' => 'day.invalid']);
        }

        return EventDays::bounds($day, $event->timezone);
    }

    /**
     * Filtre d'emplacement : l'emplacement et ses sous-emplacements, dans le lieu de l'évènement.
     * Un identifiant d'un autre lieu ne correspond à rien (SEC-07).
     *
     * @param array<string, mixed> $context
     *
     * @return list<Location>|null nul sans filtre
     */
    private function locationFilter(Event $event, array $context): ?array
    {
        $value = Api::request($context)->query->get('locationId');
        if (null === $value || '' === $value) {
            return null;
        }
        $uuid = Api::uuid($value);
        if (null === $uuid) {
            Violations::fail(['locationId' => 'uuid.invalid']);
        }
        $location = $this->em->find(Location::class, $uuid);
        if (null === $location || !$location->venue->id->equals($event->venue->id)) {
            return [];
        }

        return $this->subtree($location);
    }

    /**
     * @return list<Location>
     */
    private function subtree(Location $root): array
    {
        $all = [$root];
        $level = [$root];
        for ($depth = 0; [] !== $level && $depth < 8; ++$depth) {
            /** @var list<Location> $level */
            $level = $this->em->getRepository(Location::class)->findBy(['parent' => $level]);
            array_push($all, ...$level);
        }

        return $all;
    }

    /**
     * PROG-01 : la frise d'un jour, non paginée. Un créneau figure au jour de son début.
     *
     * @param array<string, mixed> $context
     *
     * @return list<\App\ApiResource\Schedule\TimeSlotForManager>
     */
    private function timeSlots(Event $event, array $context): array
    {
        $bounds = $this->dayBounds($event, $context, true);
        \assert(null !== $bounds);
        $qb = $this->em->createQueryBuilder()
            ->select('t', 'l')->from(TimeSlot::class, 't')->join('t.location', 'l')
            ->where('t.event = :event AND t.startsAt >= :from AND t.startsAt < :to')
            ->setParameter('event', $event)->setParameter('from', $bounds[0], Types::DATETIMETZ_IMMUTABLE)->setParameter('to', $bounds[1], Types::DATETIMETZ_IMMUTABLE)
            ->orderBy('t.startsAt', 'ASC')->addOrderBy('t.id', 'ASC');
        $locations = $this->locationFilter($event, $context);
        if (null !== $locations) {
            $qb->andWhere('t.location IN (:locations)')->setParameter('locations', $locations);
        }
        $state = Api::request($context)->query->getString('state');
        $filled = \sprintf('EXISTS (SELECT 1 FROM %s fs WHERE fs.timeSlot = t AND fs.status = :planned)', Session::class);
        if ('empty' === $state) {
            $qb->andWhere('NOT '.$filled)->setParameter('planned', SessionStatus::Planned);
        } elseif ('filled' === $state) {
            $qb->andWhere($filled)->setParameter('planned', SessionStatus::Planned);
        }
        /** @var list<TimeSlot> $slots */
        $slots = $qb->getQuery()->getResult();

        return $this->view->slots($event, $slots);
    }

    /**
     * @param array<string, mixed> $context
     *
     * @return list<Session> chronologiques
     */
    private function eventSessions(Event $event, array $context, ?int $limit = null): array
    {
        $qb = $this->sessionsOf($event);
        $bounds = $this->dayBounds($event, $context, false);
        if (null !== $bounds) {
            $qb->andWhere('s.startsAt >= :from AND s.startsAt < :to')->setParameter('from', $bounds[0], Types::DATETIMETZ_IMMUTABLE)->setParameter('to', $bounds[1], Types::DATETIMETZ_IMMUTABLE);
        }
        $status = SessionStatus::tryFrom(Api::request($context)->query->getString('status'));
        if (null !== $status) {
            $qb->andWhere('s.status = :status')->setParameter('status', $status);
        }
        $locations = $this->locationFilter($event, $context);
        if (null !== $locations) {
            $qb->andWhere('s.location IN (:locations)')->setParameter('locations', $locations);
        }
        $this->search($qb, $context);
        if (null !== $limit) {
            $qb->setMaxResults($limit);
        }
        /** @var list<Session> $sessions */
        $sessions = $qb->getQuery()->getResult();

        return $sessions;
    }

    private function sessionsOf(Event $event): QueryBuilder
    {
        return $this->em->createQueryBuilder()
            ->select('s', 'l')->from(Session::class, 's')->join('s.location', 'l')
            ->where('s.event = :event')->setParameter('event', $event)
            ->orderBy('s.startsAt', 'ASC')->addOrderBy('s.id', 'ASC');
    }

    /**
     * Recherche par nom, insensible à la casse ; les jokers saisis sont pris littéralement.
     *
     * @param array<string, mixed> $context
     */
    private function search(QueryBuilder $qb, array $context): void
    {
        $search = trim(Api::request($context)->query->getString('search'));
        if ('' !== $search) {
            $qb->andWhere('LOWER(s.title) LIKE :search')->setParameter('search', '%'.addcslashes(mb_strtolower(mb_substr($search, 0, 100)), '%_\\').'%');
        }
    }

    /**
     * @return list<Activity>
     */
    private function organizationActivities(Event $event): array
    {
        /** @var list<Activity> $activities */
        $activities = $this->em->getRepository(Activity::class)->findBy(['organizerEvent' => $event], ['name' => 'ASC', 'id' => 'ASC']);

        return $activities;
    }

    /**
     * PROP-09, SEC-03, SEC-25 : les séances dont le compte est animateur validé, sur des évènements
     * publiés (sur un évènement dépublié ou archivé il ne lui reste que sa proposition).
     *
     * @param array<string, mixed> $context
     *
     * @return list<Session>
     */
    private function mySessions(array $context): array
    {
        $qb = $this->em->createQueryBuilder()
            ->select('s', 'e', 'l')->from(Session::class, 's')->join('s.event', 'e')->join('s.location', 'l')
            ->where(\sprintf('EXISTS (SELECT 1 FROM %s h WHERE h.session = s AND h.user = :user)', SessionHost::class))
            ->andWhere('e.status = :published')
            ->setParameter('user', $this->session->requireUser())->setParameter('published', EventStatus::Published)
            ->orderBy('s.startsAt', 'ASC')->addOrderBy('s.id', 'ASC');
        $event = $this->eventFilter($context);
        if (false === $event) {
            return [];
        }
        if (null !== $event) {
            $qb->andWhere('s.event = :event')->setParameter('event', $event);
        }
        /** @var list<Session> $sessions */
        $sessions = $qb->getQuery()->getResult();

        return $sessions;
    }

    /**
     * @param array<string, mixed> $context
     *
     * @return Event|false|null nul sans filtre ; faux si l'évènement demandé n'existe pas (liste vide)
     */
    private function eventFilter(array $context): Event|false|null
    {
        $value = Api::request($context)->query->get('eventId');
        if (null === $value || '' === $value) {
            return null;
        }
        $uuid = Api::uuid($value);
        if (null === $uuid) {
            Violations::fail(['eventId' => 'uuid.invalid']);
        }

        return $this->em->find(Event::class, $uuid) ?? false;
    }

    /**
     * PUB-08 : inscriptions, séances animées et créneaux bénévoles du compte dans une même
     * chronologie. Chaque domaine apporte ses éléments (`MyScheduleContributor`).
     *
     * @param array<string, mixed> $context
     *
     * @return list<MyScheduleItem>
     */
    private function mySchedule(array $context): array
    {
        $event = $this->eventFilter($context);
        if (false === $event) {
            return [];
        }
        $user = $this->session->requireUser();
        $items = [];
        foreach ($this->contributors as $contributor) {
            foreach ($contributor->items($user, $event) as $item) {
                $items[] = $item;
            }
        }
        usort($items, static fn (MyScheduleItem $a, MyScheduleItem $b): int => [$a->startsAt, $a->endsAt, $a->kind, $a->id->toRfc4122()] <=> [$b->startsAt, $b->endsAt, $b->kind, $b->id->toRfc4122()]);

        return $items;
    }

    /**
     * SEC-25, EVT-14 : le programme public n'existe que pour un évènement publié au programme publié.
     */
    private function publicEvent(mixed $slug): Event
    {
        if (!\is_string($slug) || '' === $slug) {
            throw Api::notFound();
        }
        $event = $this->em->getRepository(Event::class)->findOneBy(['slug' => $slug, 'status' => EventStatus::Published]);
        if (null === $event || !EventLifecycle::isSchedulePublic($event->status, $event->schedulePublished)) {
            throw Api::notFound();
        }

        return $event;
    }

    /**
     * Séances visibles : planifiées, ou annulées tant que l'évènement n'est pas terminé (PROG-09).
     */
    private function publicSessionsOf(Event $event): QueryBuilder
    {
        $qb = $this->sessionsOf($event)->andWhere('s.visible = true');
        if (EventLifecycle::isFinished($event->endsAt, $this->clock->now())) {
            $qb->andWhere('s.status = :planned')->setParameter('planned', SessionStatus::Planned);
        }

        return $qb;
    }

    /**
     * PUB-03, PUB-04 : un jour du programme. Une séance passant minuit figure au jour de son début.
     *
     * @param array<string, mixed> $context
     *
     * @return list<\App\ApiResource\Schedule\PublicSession>
     */
    private function publicDay(Event $event, array $context): array
    {
        $bounds = $this->dayBounds($event, $context, true);
        \assert(null !== $bounds);
        $query = Api::request($context)->query;
        $qb = $this->publicSessionsOf($event)
            ->andWhere('s.startsAt >= :from AND s.startsAt < :to')->setParameter('from', $bounds[0], Types::DATETIMETZ_IMMUTABLE)->setParameter('to', $bounds[1], Types::DATETIMETZ_IMMUTABLE)
            ->setMaxResults(self::DAY_LIMIT);
        $type = ActivityType::tryFrom($query->getString('type'));
        if (null !== $type) {
            $qb->andWhere('s.activityType = :type')->setParameter('type', $type);
        }
        $locations = $this->locationFilter($event, $context);
        if (null !== $locations) {
            $qb->andWhere('s.location IN (:locations)')->setParameter('locations', $locations);
        }
        $this->search($qb, $context);
        /** @var list<Session> $sessions */
        $sessions = $qb->getQuery()->getResult();
        $views = $this->view->publicSessions($sessions);

        if (Api::flag($context, 'available')) {
            // « Avec places disponibles » : planifiée, d'entrée libre ou non complète.
            $views = array_values(array_filter($views, static fn (\App\ApiResource\Schedule\PublicSession $s): bool => SessionStatus::Planned === $s->status && (SessionAccess::Free === $s->access || !$s->full)));
        }

        return $views;
    }

    /**
     * PUB-05 : séances de l'emplacement et de ses sous-emplacements sur toute la durée de
     * l'évènement, plus celles des ancêtres qui n'occupent pas tout leur emplacement (PROG-R2).
     * Un emplacement d'un autre lieu répond 404.
     *
     * @return list<\App\ApiResource\Schedule\PublicSession>
     */
    private function publicLocationSessions(Event $event, mixed $locationId): array
    {
        $location = $this->find(Location::class, $locationId);
        if (!$location->venue->id->equals($event->venue->id)) {
            throw Api::notFound();
        }
        $ancestors = [];
        for ($parent = $location->parent, $depth = 0; null !== $parent && $depth < 8; $parent = $parent->parent, ++$depth) {
            $ancestors[] = $parent;
        }
        $qb = $this->publicSessionsOf($event)->leftJoin('s.timeSlot', 't')->setMaxResults(self::DAY_LIMIT * 4);
        if ([] === $ancestors) {
            $qb->andWhere('s.location IN (:subtree)');
        } else {
            $qb->andWhere('s.location IN (:subtree) OR (s.location IN (:ancestors) AND t.exclusive = false)')->setParameter('ancestors', $ancestors);
        }
        /** @var list<Session> $sessions */
        $sessions = $qb->setParameter('subtree', $this->subtree($location))->getQuery()->getResult();

        return $this->view->publicSessions($sessions);
    }

    /**
     * PUB-04, PUB-05 : arbre des emplacements du lieu pour les filtres et les pages d'emplacement —
     * actifs, ou portant une séance visible. Nom, type, rang et notes d'accessibilité seulement.
     *
     * @return list<\App\ApiResource\Schedule\PublicLocation>
     */
    private function publicLocations(Event $event): array
    {
        /** @var list<Location> $locations */
        $locations = $this->em->createQueryBuilder()
            ->select('l')->from(Location::class, 'l')
            ->where('l.venue = :venue')
            ->andWhere(\sprintf('l.active = true OR EXISTS (SELECT 1 FROM %s s WHERE s.location = l AND s.event = :event AND s.visible = true)', Session::class))
            ->setParameter('venue', $event->venue)->setParameter('event', $event)
            ->orderBy('l.position', 'ASC')->addOrderBy('l.name', 'ASC')->addOrderBy('l.id', 'ASC')
            ->getQuery()->getResult();

        // Ordre de l'agencement (LIEU-04) : parcours en profondeur, par rang.
        $children = [];
        foreach ($locations as $location) {
            $children[$location->parent?->id->toRfc4122() ?? ''][] = $location;
        }
        $known = [];
        foreach ($locations as $location) {
            $known[$location->id->toRfc4122()] = true;
        }
        $ordered = [];
        $walk = static function (string $parent) use (&$walk, &$ordered, $children): void {
            foreach ($children[$parent] ?? [] as $child) {
                $ordered[] = $child;
                $walk($child->id->toRfc4122());
            }
        };
        $walk('');
        // Enfants dont le parent n'est pas listé (parent désactivé) : à la suite.
        foreach ($children as $parent => $orphans) {
            if ('' !== $parent && !isset($known[$parent])) {
                foreach ($orphans as $orphan) {
                    $ordered[] = $orphan;
                    $walk($orphan->id->toRfc4122());
                }
            }
        }

        return array_map($this->view->publicLocation(...), $ordered);
    }

    private function publicSession(mixed $id): \App\ApiResource\Schedule\PublicSession
    {
        $session = $this->find(Session::class, $id);
        $event = $session->event;
        if (!EventLifecycle::isSchedulePublic($event->status, $event->schedulePublished) || !$session->visible) {
            throw Api::notFound();
        }
        if (SessionStatus::Cancelled === $session->status && EventLifecycle::isFinished($event->endsAt, $this->clock->now())) {
            throw Api::notFound();
        }

        return $this->view->publicSessions([$session])[0];
    }

    /**
     * PROG-11, SEC-08 : programme en CSV (par jour, par emplacement). Aucune coordonnée ; cellules
     * neutralisées contre l'injection de formules ; export journalisé (EVT-15) et limité en débit.
     *
     * @param array<string, mixed> $context
     */
    private function export(Event $event, array $context): Response
    {
        $user = $this->session->requireUser();
        $this->rateLimit->consume('export_account', $this->rateLimit->accountKey($user));

        $sessions = $this->eventSessions($event, $context, self::EXPORT_LIMIT);
        $seats = $this->reader->seatsTaken($sessions);
        $hosts = $this->reader->hostNames($sessions);
        $zone = new \DateTimeZone($event->timezone);

        $csv = "\u{FEFF}".CsvCell::line(['day', 'start', 'end', 'location', 'title', 'type', 'hosts', 'access', 'registrations_open', 'capacity', 'seats_taken', 'visible', 'status', 'cancellation_reason']);
        foreach ($sessions as $session) {
            $id = $session->id->toRfc4122();
            $start = $session->startsAt->setTimezone($zone);
            $csv .= CsvCell::line([
                $start->format('Y-m-d'),
                $start->format('H:i'),
                $session->endsAt->setTimezone($zone)->format('H:i'),
                $this->reader->fullName($session->location),
                $session->title,
                $session->activityType->value,
                implode(', ', $hosts[$id] ?? []),
                $session->access->value,
                $session->registrationsOpen ? 'yes' : 'no',
                $session->capacity,
                $seats[$id] ?? 0,
                $session->visible ? 'yes' : 'no',
                $session->status->value,
                SessionStatus::Cancelled === $session->status ? $session->cancellationReason : null,
            ]);
        }
        $this->audit->log('event.schedule.exported', $event, data: ['sessions' => \count($sessions)], actor: $user);

        return new Response($csv, 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => \sprintf('attachment; filename="programme-%s.csv"', preg_replace('/[^a-z0-9-]+/', '-', $event->slug)),
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ] + Strict::NO_OFFLINE_CACHE);
    }
}
