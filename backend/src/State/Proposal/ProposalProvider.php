<?php

declare(strict_types=1);

namespace App\State\Proposal;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\Pagination;
use ApiPlatform\State\ProviderInterface;
use App\ApiResource\Proposal\ProposableLocation;
use App\ApiResource\Proposal\ProposableSlot;
use App\Domain\Event\EventLifecycle;
use App\Domain\Venue\Layout\VenueLayout;
use App\Entity\ActivityHost;
use App\Entity\Enum\EventStatus;
use App\Entity\Enum\ProposalStatus;
use App\Entity\Enum\RequestStatus;
use App\Entity\Enum\SessionStatus;
use App\Entity\Event;
use App\Entity\Location;
use App\Entity\Proposal;
use App\Entity\Session;
use App\Entity\SessionCancellationRequest;
use App\Entity\TimeSlot;
use App\Security\Http\Violations;
use App\Security\Session\CurrentSession;
use App\State\Activity\QueryPage;
use App\State\Event\Api;
use App\State\Event\WriteTarget;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Lectures des propositions, des créneaux proposables et des demandes d'annulation (PROP-04 à
 * PROP-07, PROP-13), et cible des écritures. Le droit sur l'objet de l'URL est vérifié par le voter.
 *
 * @implements ProviderInterface<object>
 */
final readonly class ProposalProvider implements ProviderInterface
{
    /** Lecture non paginée, bornée (exception à RT-08). */
    public const int SLOT_LIMIT = 500;

    public function __construct(
        private EntityManagerInterface $em,
        private ProposalView $view,
        private CurrentSession $session,
        private QueryPage $pages,
        private Pagination $pagination,
        private ClockInterface $clock,
        private VenueLayout $layout,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): object|array
    {
        $target = $uriVariables['id'] ?? null;

        return match (Api::operationId($operation)) {
            'listMyProposals' => $this->mine($operation, $context),
            'getMyProposal' => $this->view->mine([$this->find(Proposal::class, $target)])[0],
            'listProposableSlots' => $this->proposableSlots($this->find(Event::class, $target)),
            'listProposableLocations' => $this->proposableLocations($this->find(Event::class, $target)),
            'listPublicProposableSlots' => $this->proposableSlots($this->publicEvent($uriVariables['slug'] ?? null)),
            'listEventProposals' => $this->received($this->find(Event::class, $target), $operation, $context),
            'getProposal' => $this->view->forManager([$this->find(Proposal::class, $target)])[0],
            'listMySessionCancellationRequests' => Api::page($this->em->getRepository(SessionCancellationRequest::class)->findBy(['session' => $this->find(Session::class, $target)], ['createdAt' => 'DESC', 'id' => 'DESC']), fn (array $page): array => array_map($this->view->myCancellation(...), $page), $this->pagination, $operation, $context),
            'listSessionCancellationRequests' => $this->cancellationRequests($this->find(Event::class, $target), $operation, $context),
            'submitProposal' => new WriteTarget($this->find(Event::class, $target)->id->toRfc4122()),
            'requestSessionCancellation' => new WriteTarget($this->find(Session::class, $target)->id->toRfc4122()),
            'acceptSessionCancellation', 'declineSessionCancellation' => new WriteTarget($this->find(SessionCancellationRequest::class, $target)->id->toRfc4122()),
            default => new WriteTarget($this->find(Proposal::class, $target)->id->toRfc4122()),
        };
    }

    /**
     * SEC-03 : les propositions des activités que le compte anime, quel que soit l'état de l'évènement.
     *
     * @param array<string, mixed> $context
     */
    private function mine(Operation $operation, array $context): object
    {
        $qb = $this->em->createQueryBuilder()
            ->select('p', 'a', 'e')->from(Proposal::class, 'p')->join('p.activity', 'a')->join('p.event', 'e')
            ->where(\sprintf('EXISTS (SELECT 1 FROM %s h WHERE h.activity = p.activity AND h.user = :user)', ActivityHost::class))
            ->setParameter('user', $this->session->requireUser())
            ->orderBy('p.createdAt', 'DESC')->addOrderBy('p.id', 'DESC');
        $eventId = Api::request($context)->query->getString('eventId');
        if ('' !== $eventId) {
            $uuid = Api::uuid($eventId);
            if (null === $uuid) {
                Violations::fail(['eventId' => 'uuid.invalid']);
            }
            $qb->andWhere('e.id = :event')->setParameter('event', $uuid->toRfc4122());
        }

        return $this->pages->of($qb, Proposal::class, $this->view->mine(...), $operation, $context);
    }

    /**
     * PROP-07 : la file des propositions, à traiter d'abord. Recherche sur le nom de l'activité.
     *
     * @param array<string, mixed> $context
     */
    private function received(Event $event, Operation $operation, array $context): object
    {
        $qb = $this->em->createQueryBuilder()
            ->select('p', 'a')->from(Proposal::class, 'p')->join('p.activity', 'a')
            ->addSelect('CASE WHEN p.status = :submitted THEN 0 WHEN p.status = :shortlisted THEN 1 ELSE 2 END AS HIDDEN queue')
            ->where('p.event = :event')->setParameter('event', $event)
            ->setParameter('submitted', ProposalStatus::Submitted)->setParameter('shortlisted', ProposalStatus::Shortlisted)
            ->orderBy('queue', 'ASC')->addOrderBy('p.createdAt', 'ASC')->addOrderBy('p.id', 'ASC');
        $query = Api::request($context)->query;
        $status = ProposalStatus::tryFrom($query->getString('status'));
        if (null !== $status) {
            $qb->andWhere('p.status = :status')->setParameter('status', $status);
        }
        $search = trim($query->getString('search'));
        if ('' !== $search) {
            $qb->andWhere('LOWER(a.name) LIKE :search')->setParameter('search', '%'.addcslashes(mb_strtolower(mb_substr($search, 0, 100)), '%_\\').'%');
        }

        return $this->pages->of($qb, Proposal::class, $this->view->forManager(...), $operation, $context);
    }

    /**
     * PROP-04 : le formulaire se consulte sans compte, mais « aucun créneau n'est exposé par l'API
     * publique » tant que le programme n'est pas publié (EVT-14, SEC-25) : 404 dans ce cas, comme
     * pour un évènement non publié.
     */
    private function publicEvent(mixed $slug): Event
    {
        $event = \is_string($slug) && '' !== $slug ? $this->em->getRepository(Event::class)->findOneBy(['slug' => $slug, 'status' => EventStatus::Published]) : null;

        return true === $event?->schedulePublished ? $event : throw Api::notFound();
    }

    /**
     * PROP-04, PROG-02 : créneaux « proposables », vides et à venir. 404 quand les propositions
     * sont fermées : ne pas exposer à tout compte les créneaux d'un programme non publié (Q-b04).
     *
     * @return list<ProposableSlot>
     */
    private function proposableSlots(Event $event): array
    {
        $now = $this->clock->now();
        $this->requireOpen($event, $now);
        /** @var list<TimeSlot> $slots */
        $slots = $this->em->createQueryBuilder()
            ->select('t', 'l')->from(TimeSlot::class, 't')->join('t.location', 'l')
            ->where('t.event = :event AND t.proposable = true AND t.startsAt > :now')
            ->andWhere(\sprintf('NOT EXISTS (SELECT 1 FROM %s s WHERE s.timeSlot = t AND s.status = :planned)', Session::class))
            ->setParameter('event', $event)->setParameter('now', $now, Types::DATETIMETZ_IMMUTABLE)->setParameter('planned', SessionStatus::Planned)
            ->orderBy('t.startsAt', 'ASC')->addOrderBy('t.id', 'ASC')
            ->setMaxResults(self::SLOT_LIMIT)
            ->getQuery()->getResult();

        return array_map($this->view->proposableSlot(...), $slots);
    }

    /**
     * PROP-04, SEC-25 : emplacements actifs du lieu, dans l'ordre de l'agencement — les seuls qu'une
     * suggestion accepte. Mêmes conditions que les créneaux : évènement publié (voter), propositions
     * ouvertes. Ni capacité, ni matériel, ni programme.
     *
     * @return list<ProposableLocation>
     */
    private function proposableLocations(Event $event): array
    {
        $this->requireOpen($event, $this->clock->now());
        $tree = $this->layout->tree($event->venue);
        $active = array_filter($tree->ordered(), static fn (Location $location): bool => $location->active);

        return array_map(static fn (Location $location): ProposableLocation => new ProposableLocation($location->id, $tree->fullName($location)), array_values($active));
    }

    private function requireOpen(Event $event, \DateTimeImmutable $now): void
    {
        if (!EventLifecycle::isOpenUntil($event->proposalsOpen, $event->proposalsDeadline, $event->endsAt, $now)) {
            throw Api::notFound();
        }
    }

    /**
     * @param array<string, mixed> $context
     */
    private function cancellationRequests(Event $event, Operation $operation, array $context): object
    {
        $qb = $this->em->createQueryBuilder()
            ->select('r', 's')->from(SessionCancellationRequest::class, 'r')->join('r.session', 's')
            ->addSelect('CASE WHEN r.status = :open THEN 0 ELSE 1 END AS HIDDEN queue')
            ->where('s.event = :event')->setParameter('event', $event)->setParameter('open', RequestStatus::Open)
            ->orderBy('queue', 'ASC')->addOrderBy('r.createdAt', 'ASC')->addOrderBy('r.id', 'ASC');
        $status = RequestStatus::tryFrom(Api::request($context)->query->getString('status'));
        if (null !== $status) {
            $qb->andWhere('r.status = :status')->setParameter('status', $status);
        }

        return $this->pages->of($qb, SessionCancellationRequest::class, fn (array $rows): array => array_map($this->view->cancellation(...), $rows), $operation, $context);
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
}
