<?php

declare(strict_types=1);

namespace App\State\Volunteer;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\Pagination;
use ApiPlatform\State\Pagination\TraversablePaginator;
use ApiPlatform\State\ProviderInterface;
use App\ApiResource\Volunteer\CoverageSlice;
use App\ApiResource\Volunteer\MyVolunteerTeam;
use App\ApiResource\Volunteer\SessionVolunteerForHost;
use App\ApiResource\Volunteer\UnderstaffedShift;
use App\ApiResource\Volunteer\VolunteerContact;
use App\ApiResource\Volunteer\VolunteerCoverage;
use App\ApiResource\Volunteer\VolunteerLocationOption;
use App\ApiResource\Volunteer\VolunteerSessionOption;
use App\ApiResource\Volunteer\VolunteerTeamView;
use App\Domain\Event\EventLifecycle;
use App\Domain\Event\ShiftStaffing;
use App\Domain\Schedule\EventDays;
use App\Domain\Venue\Layout\VenueLayout;
use App\Domain\Volunteer\AssignmentTransitions;
use App\Domain\Volunteer\Audit\Ref\Event as EventRef;
use App\Domain\Volunteer\Audit\Ref\Volunteer as VolunteerRef;
use App\Domain\Volunteer\Coverage;
use App\Entity\Enum\EventStatus;
use App\Entity\Enum\SessionStatus;
use App\Entity\Enum\VolunteerStatus;
use App\Entity\Enum\WishStatus;
use App\Entity\Event;
use App\Entity\Location;
use App\Entity\Session;
use App\Entity\ShiftAssignment;
use App\Entity\ShiftWish;
use App\Entity\TeamLead;
use App\Entity\Volunteer;
use App\Entity\VolunteerPost;
use App\Entity\VolunteerRequest;
use App\Entity\VolunteerShift;
use App\Entity\VolunteerTeam;
use App\Security\Audit\AuditLogger;
use App\Security\Http\Violations;
use App\Security\Session\CurrentSession;
use App\State\Common\Pages;
use App\State\Common\SubjectProvider;
use App\State\Event\Api;
use App\State\Schedule\ScheduleReader;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Uid\Uuid;

/**
 * Lectures des organisateurs (GE, RE, SA) et de l'animateur d'une séance. Le voter a déjà accordé
 * l'accès ; ici on **restreint** : un responsable d'équipe ne reçoit que ce qui touche à ses
 * équipes, et que les bénévoles acceptés (BENO-09, SEC-03).
 *
 * @implements ProviderInterface<object>
 */
final readonly class VolunteerOrganizationProvider implements ProviderInterface
{
    public function __construct(
        private EntityManagerInterface $em,
        private SubjectProvider $subjects,
        private VolunteerAccess $access,
        private VolunteerReader $reader,
        private VolunteerView $view,
        private VolunteerExports $exports,
        private ScheduleReader $schedule,
        private VenueLayout $layout,
        private Pagination $pagination,
        private Pages $pages,
        private CurrentSession $session,
        private AuditLogger $audit,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return object|array<mixed>|null
     */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): object|array|null
    {
        $id = Api::operationId($operation);

        return match ($id) {
            'listVolunteerTeams' => $this->teams($this->event($uriVariables)),
            'listMyVolunteerTeams' => $this->pages->ofList($this->ledTeams(), $operation, $context),
            'listVolunteerLocations' => $this->locationOptions($this->event($uriVariables)),
            'listVolunteerSessions' => $this->sessionOptions($this->event($uriVariables), $operation, $context),
            'getVolunteerShift' => $this->view->shifts([$this->subjects->require(VolunteerShift::class, $uriVariables)])[0],
            'listVolunteerPosts' => $this->view->posts($this->posts($this->event($uriVariables), Api::request($context)->query->getString('teamId'))),
            'listVolunteerShifts' => Api::page($this->shifts($this->event($uriVariables), Api::request($context)), $this->view->shifts(...), $this->pagination, $operation, $context),
            'getVolunteerCoverage' => $this->coverage($this->event($uriVariables), Api::request($context)),
            'listEventVolunteers' => $this->page($this->volunteers($this->event($uriVariables), Api::request($context)), Volunteer::class, fn (array $rows): array => $this->view->forManager($rows, $this->session->requireUser()), $operation, $context),
            'getVolunteer' => $this->view->forManager([$this->subjects->require(Volunteer::class, $uriVariables)], $this->session->requireUser())[0],
            'listAcceptedVolunteers' => $this->accepted($this->event($uriVariables), $operation, $context),
            'getVolunteerContact' => $this->contact($this->subjects->require(Volunteer::class, $uriVariables)),
            'listShiftWishes' => $this->page($this->wishes($this->event($uriVariables), Api::request($context)), ShiftWish::class, fn (array $rows): array => array_map($this->view->wish(...), $rows), $operation, $context),
            'listShiftAssignments' => $this->page($this->assignments($this->event($uriVariables), Api::request($context)), ShiftAssignment::class, fn (array $rows): array => array_map($this->view->assignment(...), $rows), $operation, $context),
            'listVolunteerRequests' => $this->page($this->requests($this->event($uriVariables), Api::request($context)), VolunteerRequest::class, fn (array $rows): array => array_map($this->view->request(...), $rows), $operation, $context),
            'listMyVolunteerRequests' => $this->page($this->sessionRequests($this->subjects->require(Session::class, $uriVariables)), VolunteerRequest::class, fn (array $rows): array => array_map($this->view->myRequest(...), $rows), $operation, $context),
            'listSessionVolunteers' => $this->sessionVolunteers($this->subjects->require(Session::class, $uriVariables)),
            'exportEventVolunteers' => $this->exports->volunteers($this->event($uriVariables)),
            'exportVolunteerPlanning' => $this->exports->planning($this->event($uriVariables), Api::request($context)->query->getString('groupBy')),
            'createVolunteerPost' => $this->postTarget($this->event($uriVariables), $context),
            'updateVolunteerPost' => $this->postChange($this->subjects->require(VolunteerPost::class, $uriVariables), $context),
            // Écritures : l'objet que le voter vient d'autoriser.
            default => $this->subjects->provide($operation, $uriVariables, $context),
        };
    }

    /**
     * @param array<string, mixed> $uriVariables
     */
    private function event(array $uriVariables): Event
    {
        return $this->subjects->require(Event::class, $uriVariables);
    }

    /**
     * @return list<VolunteerTeam>|null
     */
    private function scope(Event $event): ?array
    {
        return $this->access->scope($event, $this->session->requireUser());
    }

    // ---- Espace du responsable d'équipe ----

    /**
     * Équipes dont le compte est responsable, par début d'évènement (SEC-03). Un évènement archivé
     * ne lui est plus accessible (Q-b06) : il n'y figure pas.
     *
     * @return list<MyVolunteerTeam>
     */
    private function ledTeams(): array
    {
        /** @var list<VolunteerTeam> $teams */
        $teams = $this->em->createQuery(\sprintf('SELECT t, e FROM %s t JOIN t.event e WHERE e.status <> :archived AND EXISTS (SELECT 1 FROM %s l WHERE l.team = t AND l.user = :user) ORDER BY e.startsAt ASC, e.id ASC, t.position ASC, t.id ASC', VolunteerTeam::class, TeamLead::class))
            ->setParameters(['archived' => EventStatus::Archived, 'user' => $this->session->requireUser()])->getResult();
        $now = $this->clock->now();

        return array_map(function (VolunteerTeam $team) use ($now): MyVolunteerTeam {
            $event = $team->event;
            $shifts = array_values(array_filter($this->reader->shiftsOf($this->reader->posts($event, [$team])), static fn (VolunteerShift $shift): bool => $shift->endsAt > $now));
            $filled = $this->reader->filled($shifts);
            $wishes = $this->em->createQuery(\sprintf('SELECT COUNT(w.id) FROM %s w JOIN w.post p JOIN w.volunteer v WHERE p.team = :team AND w.status = :pending AND v.status = :accepted', ShiftWish::class))
                ->setParameters(['team' => $team, 'pending' => WishStatus::Pending, 'accepted' => VolunteerStatus::Accepted])->getSingleScalarResult();

            return new MyVolunteerTeam(
                id: $team->id,
                name: $team->name,
                color: $team->color,
                eventId: $event->id,
                eventName: $event->name,
                eventStatus: $event->status,
                finished: EventLifecycle::isFinished($event->endsAt, $now),
                startsAt: VolunteerView::local($event->startsAt, $event),
                endsAt: VolunteerView::local($event->endsAt, $event),
                timezone: $event->timezone,
                understaffedShifts: \count(array_filter($shifts, static fn (VolunteerShift $shift): bool => ShiftStaffing::missing($shift->minVolunteers, $filled[$shift->id->toRfc4122()] ?? 0) > 0)),
                pendingWishes: (int) $wishes,
            );
        }, $teams);
    }

    /**
     * BENO-R1 : emplacements actifs du lieu, dans l'ordre de l'agencement.
     *
     * @return list<VolunteerLocationOption>
     */
    private function locationOptions(Event $event): array
    {
        $tree = $this->layout->tree($event->venue);

        return array_values(array_map(
            static fn (Location $location): VolunteerLocationOption => new VolunteerLocationOption($location->id, $location->type, $tree->fullName($location)),
            array_filter($tree->ordered(), static fn (Location $location): bool => $location->active),
        ));
    }

    /**
     * BENO-03 : séances planifiées. Une séance masquée du public reste réservée aux gestionnaires.
     *
     * @param array<string, mixed> $context
     */
    private function sessionOptions(Event $event, Operation $operation, array $context): object
    {
        $qb = $this->em->createQueryBuilder()->select('s', 'l')->from(Session::class, 's')->join('s.location', 'l')
            ->where('s.event = :event AND s.status = :planned')->setParameter('event', $event)->setParameter('planned', SessionStatus::Planned)
            ->orderBy('s.startsAt', 'ASC')->addOrderBy('s.id', 'ASC');
        if (null !== $this->scope($event)) {
            $qb->andWhere('s.visible = true');
        }

        return $this->page($qb, Session::class, fn (array $rows): array => array_map(fn (Session $session): VolunteerSessionOption => new VolunteerSessionOption(
            id: $session->id,
            title: $session->title,
            startsAt: VolunteerView::local($session->startsAt, $event),
            endsAt: VolunteerView::local($session->endsAt, $event),
            locationFullName: $this->schedule->fullName($session->location),
        ), $rows), $operation, $context);
    }

    // ---- Équipes, postes, créneaux, couverture ----

    /**
     * @return list<VolunteerTeamView>
     */
    private function teams(Event $event): array
    {
        $scope = $this->scope($event);

        return $this->view->teams($scope ?? $this->em->getRepository(VolunteerTeam::class)->findBy(['event' => $event], ['position' => 'ASC', 'id' => 'ASC']), null === $scope);
    }

    /**
     * Postes que le demandeur peut lire, éventuellement d'une seule équipe ou d'un seul poste.
     *
     * @return list<VolunteerPost>
     */
    private function posts(Event $event, string $teamId = '', string $postId = ''): array
    {
        return array_values(array_filter(
            $this->reader->posts($event, $this->scope($event)),
            static fn (VolunteerPost $post): bool => ('' === $teamId || $post->team?->id->toRfc4122() === strtolower($teamId)) && ('' === $postId || $post->id->toRfc4122() === strtolower($postId)),
        ));
    }

    /**
     * @return list<VolunteerShift>
     */
    private function shifts(Event $event, Request $request): array
    {
        $shifts = $this->reader->shiftsOf($this->posts($event, $request->query->getString('teamId'), $request->query->getString('postId')));
        $sessionId = strtolower($request->query->getString('sessionId'));
        $bounds = self::day($event, $request);

        return array_values(array_filter($shifts, static fn (VolunteerShift $shift): bool => ('' === $sessionId || $shift->session?->id->toRfc4122() === $sessionId)
            && (null === $bounds || ($shift->startsAt < $bounds[1] && $shift->endsAt > $bounds[0]))));
    }

    private function coverage(Event $event, Request $request): VolunteerCoverage
    {
        $bounds = self::day($event, $request);
        $shifts = $this->reader->shiftsOf($this->posts($event, $request->query->getString('team')));
        $filled = $this->reader->filled($shifts);
        $rows = [];
        $names = [];
        $posts = [];
        foreach ($shifts as $shift) {
            if (null !== $bounds && ($shift->startsAt >= $bounds[1] || $shift->endsAt <= $bounds[0])) {
                continue;
            }
            $postId = $shift->post->id->toRfc4122();
            $names[$postId] = $shift->post->name;
            $posts[$postId] = $shift->post->id;
            $rows[] = [
                'id' => $shift->id->toRfc4122(),
                'postId' => $postId,
                'startsAt' => $shift->startsAt,
                'endsAt' => $shift->endsAt,
                'minimum' => $shift->minVolunteers,
                'assigned' => $filled[$shift->id->toRfc4122()] ?? 0,
            ];
        }
        $understaffed = Coverage::understaffed($rows, $this->clock->now());

        return new VolunteerCoverage(
            hoursToFill: ShiftStaffing::hoursToFill($understaffed),
            understaffedShifts: array_map(static fn (array $row): UnderstaffedShift => new UnderstaffedShift(
                shiftId: Uuid::fromString($row['id']),
                postId: $posts[$row['postId']],
                postName: $names[$row['postId']],
                startsAt: VolunteerView::local($row['startsAt'], $event),
                endsAt: VolunteerView::local($row['endsAt'], $event),
                minVolunteers: $row['minimum'],
                filled: $row['assigned'],
                missing: ShiftStaffing::missing($row['minimum'], $row['assigned']),
            ), $understaffed),
            slices: array_map(static fn (array $slice): CoverageSlice => new CoverageSlice($posts[$slice['postId']], VolunteerView::local($slice['startsAt'], $event), $slice['needed'], $slice['filled']), Coverage::slices($rows, $bounds[0] ?? null, $bounds[1] ?? null)),
        );
    }

    // ---- Bénévoles ----

    private function volunteers(Event $event, Request $request): QueryBuilder
    {
        $qb = $this->em->createQueryBuilder()->select('v')->from(Volunteer::class, 'v')
            ->where('v.event = :event')->setParameter('event', $event)
            ->orderBy('v.createdAt', 'ASC')->addOrderBy('v.id', 'ASC');
        if ('' !== $status = $request->query->getString('status')) {
            $qb->andWhere('v.status = :status')->setParameter('status', $status);
        }
        // Lien avec un poste ou une équipe : une affectation active, ou un souhait.
        foreach (['teamId' => 'team', 'postId' => 'id'] as $parameter => $field) {
            if ('' === $value = $request->query->getString($parameter)) {
                continue;
            }
            $posts = \sprintf('SELECT p_%1$s.id FROM %2$s p_%1$s WHERE %3$s = :%1$s', $parameter, VolunteerPost::class, 'team' === $field ? "IDENTITY(p_$parameter.team)" : "p_$parameter.id");
            $qb->andWhere(\sprintf(
                'EXISTS (SELECT 1 FROM %2$s a_%1$s JOIN a_%1$s.shift s_%1$s WHERE a_%1$s.volunteer = v AND a_%1$s.status IN (:active) AND IDENTITY(s_%1$s.post) IN (%4$s)) OR EXISTS (SELECT 1 FROM %3$s w_%1$s WHERE w_%1$s.volunteer = v AND IDENTITY(w_%1$s.post) IN (%5$s))',
                $parameter,
                ShiftAssignment::class,
                ShiftWish::class,
                $posts,
                str_replace('p_'.$parameter, 'q_'.$parameter, $posts),
            ))->setParameter($parameter, Api::uuid($value)?->toRfc4122())->setParameter('active', AssignmentTransitions::ACTIVE);
        }
        if ($request->query->has('unassigned')) {
            $qb->andWhere(\sprintf('%s EXISTS (SELECT 1 FROM %s u WHERE u.volunteer = v AND u.status IN (:active))', $request->query->getBoolean('unassigned') ? 'NOT' : '', ShiftAssignment::class))
                ->setParameter('active', AssignmentTransitions::ACTIVE);
        }
        if ('' !== $search = self::like($request)) {
            $qb->leftJoin('v.user', 'account')
                ->andWhere('LOWER(v.name) LIKE :search OR LOWER(v.emailCanonical) LIKE :search OR LOWER(account.email) LIKE :search')
                ->setParameter('search', $search);
        }

        return $qb;
    }

    /**
     * @param array<string, mixed> $context
     */
    private function accepted(Event $event, Operation $operation, array $context): object
    {
        $request = Api::request($context);
        $scope = $this->scope($event);
        $postId = $request->query->getString('postId');
        $qb = $this->em->createQueryBuilder()->select('v')->from(Volunteer::class, 'v')
            ->where('v.event = :event AND v.status = :accepted')->setParameter('event', $event)->setParameter('accepted', VolunteerStatus::Accepted)
            ->orderBy('v.name', 'ASC')->addOrderBy('v.id', 'ASC');
        if ('' !== $search = self::like($request)) {
            // Le nom seulement : une recherche par adresse révélerait des coordonnées à un responsable.
            $qb->andWhere('LOWER(v.name) LIKE :search')->setParameter('search', $search);
        }
        if ('' !== $postId) {
            // Un poste hors de son périmètre ne filtre rien d'autre qu'une liste vide.
            $posts = $this->posts($event, '', $postId);
            $qb->andWhere(\sprintf('EXISTS (SELECT 1 FROM %s a JOIN a.shift s WHERE a.volunteer = v AND a.status IN (:active) AND s.post IN (:posts)) OR EXISTS (SELECT 1 FROM %s w WHERE w.volunteer = v AND w.post IN (:posts))', ShiftAssignment::class, ShiftWish::class))
                ->setParameter('active', AssignmentTransitions::ACTIVE)->setParameter('posts', $posts);
        }

        return $this->page($qb, Volunteer::class, fn (array $rows): array => $this->view->forLead($rows, $scope, null === $scope ? [] : $this->access->readableContacts($rows, $scope)), $operation, $context);
    }

    /**
     * BENO-09, SEC-12 : chaque consultation par un responsable d'équipe est journalisée ; un
     * gestionnaire lit déjà la fiche complète.
     */
    private function contact(Volunteer $volunteer): VolunteerContact
    {
        if (!$this->access->canManage($volunteer->event, $this->session->requireUser())) {
            $this->audit->log('volunteer.contact.read', new VolunteerRef($volunteer->id), scope: new EventRef($volunteer->event->id));
        }

        return new VolunteerContact($volunteer->id, VolunteerView::email($volunteer), $volunteer->phone);
    }

    // ---- Souhaits, affectations, demandes ----

    private function wishes(Event $event, Request $request): QueryBuilder
    {
        $qb = $this->em->createQueryBuilder()->select('w', 'p', 'v')->from(ShiftWish::class, 'w')->join('w.post', 'p')->join('w.volunteer', 'v')
            ->where('p.event = :event')->setParameter('event', $event)
            ->orderBy('w.startsAt', 'ASC')->addOrderBy('w.id', 'ASC');
        $scope = $this->scope($event);
        if (null !== $scope) {
            $qb->andWhere('p.team IN (:teams) AND v.status = :accepted')->setParameter('teams', $scope)->setParameter('accepted', VolunteerStatus::Accepted);
        }
        if ('' !== $status = $request->query->getString('status')) {
            $qb->andWhere('w.status = :status')->setParameter('status', $status);
        }

        return self::filterIds($qb, $request, ['postId' => 'w.post', 'volunteerId' => 'w.volunteer']);
    }

    private function assignments(Event $event, Request $request): QueryBuilder
    {
        $qb = $this->em->createQueryBuilder()->select('a', 's', 'p', 'v')->from(ShiftAssignment::class, 'a')->join('a.shift', 's')->join('s.post', 'p')->join('a.volunteer', 'v')
            ->where('s.event = :event')->setParameter('event', $event)
            ->orderBy('s.startsAt', 'ASC')->addOrderBy('a.id', 'ASC');
        $scope = $this->scope($event);
        if (null !== $scope) {
            $qb->andWhere('p.team IN (:teams)')->setParameter('teams', $scope);
        }
        if (null !== $bounds = self::day($event, $request)) {
            $qb->andWhere('s.startsAt < :dayEnd AND s.endsAt > :dayStart')->setParameter('dayStart', $bounds[0], Types::DATETIMETZ_IMMUTABLE)->setParameter('dayEnd', $bounds[1], Types::DATETIMETZ_IMMUTABLE);
        }
        if ($request->query->getBoolean('current')) {
            // Jour J (BENO-10) : créneaux en cours et à venir, personnes attendues ou venues.
            $qb->andWhere('s.endsAt > :now AND a.status IN (:expected)')->setParameter('now', $this->clock->now(), Types::DATETIMETZ_IMMUTABLE)->setParameter('expected', AssignmentTransitions::EXPECTED);
        }

        return self::filterIds($qb, $request, ['teamId' => 'p.team', 'postId' => 's.post', 'shiftId' => 'a.shift', 'volunteerId' => 'a.volunteer']);
    }

    private function requests(Event $event, Request $request): QueryBuilder
    {
        $qb = $this->em->createQueryBuilder()->select('r', 's')->from(VolunteerRequest::class, 'r')->join('r.session', 's')
            ->where('s.event = :event')->setParameter('event', $event)
            ->orderBy('r.createdAt', 'ASC')->addOrderBy('r.id', 'ASC');
        if ('' !== $status = $request->query->getString('status')) {
            $qb->andWhere('r.status = :status')->setParameter('status', $status);
        }

        return $qb;
    }

    private function sessionRequests(Session $session): QueryBuilder
    {
        return $this->em->createQueryBuilder()->select('r')->from(VolunteerRequest::class, 'r')
            ->where('r.session = :session')->setParameter('session', $session)
            ->orderBy('r.createdAt', 'ASC')->addOrderBy('r.id', 'ASC');
    }

    /**
     * PROP-11 : bénévoles attendus ou venus sur les créneaux liés à la séance.
     *
     * @return list<SessionVolunteerForHost>
     */
    private function sessionVolunteers(Session $session): array
    {
        /** @var list<ShiftAssignment> $rows */
        $rows = $this->em->createQuery(\sprintf('SELECT a, s, p, v FROM %s a JOIN a.shift s JOIN s.post p JOIN a.volunteer v WHERE s.session = :session AND a.status IN (:expected) ORDER BY s.startsAt ASC, v.name ASC, a.id ASC', ShiftAssignment::class))
            ->setParameters(['session' => $session, 'expected' => AssignmentTransitions::EXPECTED])->getResult();

        return array_map($this->view->forHost(...), $rows);
    }

    // ---- Écritures dont le droit dépend du corps (SEC-02 : décidé avant la validation) ----

    /**
     * BENO-01 : un responsable ne crée un poste que dans **son** équipe ; toute autre équipe, ou
     * aucune, donne 404 (Q-b11), que le reste de la charge soit valide ou non.
     *
     * @param array<string, mixed> $context
     */
    private function postTarget(Event $event, array $context): Event
    {
        $this->assertTeamInScope($event, Api::bodyField($context, 'teamId'));

        return $event;
    }

    /**
     * Un responsable ne change pas l'équipe d'un poste.
     *
     * @param array<string, mixed> $context
     */
    private function postChange(VolunteerPost $post, array $context): VolunteerPost
    {
        if (null !== $this->scope($post->event) && true !== Api::uuid(Api::bodyField($context, 'teamId'))?->equals($post->team?->id)) {
            throw Api::notFound();
        }

        return $post;
    }

    private function assertTeamInScope(Event $event, mixed $teamId): void
    {
        $scope = $this->scope($event);
        $id = Api::uuid($teamId);
        if (null !== $scope && (null === $id || !array_any($scope, static fn (VolunteerTeam $team): bool => $team->id->equals($id)))) {
            throw Api::notFound();
        }
    }

    // ---- Outils ----

    /**
     * @param array<string, string> $paths paramètre de requête => association filtrée
     */
    private static function filterIds(QueryBuilder $qb, Request $request, array $paths): QueryBuilder
    {
        foreach ($paths as $parameter => $path) {
            if ('' !== $value = $request->query->getString($parameter)) {
                $qb->andWhere(\sprintf('IDENTITY(%s) = :%s', $path, $parameter))->setParameter($parameter, Api::uuid($value)?->toRfc4122());
            }
        }

        return $qb;
    }

    /**
     * Bornes du jour demandé (`day`), dans le fuseau de l'évènement.
     *
     * @return array{\DateTimeImmutable, \DateTimeImmutable}|null
     */
    private static function day(Event $event, Request $request): ?array
    {
        $day = $request->query->getString('day');
        if ('' === $day) {
            return null;
        }
        if (!EventDays::isValidDay($day)) {
            Violations::fail(['day' => 'day.invalid']);
        }

        return EventDays::bounds($day, $event->timezone);
    }

    /** Motif LIKE en minuscules, jokers de l'utilisateur neutralisés ; vide = pas de recherche. */
    private static function like(Request $request): string
    {
        $search = mb_strtolower(trim($request->query->getString('search')));

        return '' === $search ? '' : '%'.addcslashes($search, '\\%_').'%';
    }

    /**
     * @template TEntity of object
     * @template TView of object
     *
     * @param class-string<TEntity>                $class
     * @param callable(list<TEntity>): list<TView> $map
     * @param array<string, mixed>                 $context
     *
     * @return TraversablePaginator<TView>
     */
    private function page(QueryBuilder $qb, string $class, callable $map, Operation $operation, array $context): TraversablePaginator
    {
        return $this->pages->of($qb, \sprintf('COUNT(%s.id)', $qb->getRootAliases()[0]), $class, $map, $operation, $context);
    }
}
