<?php

declare(strict_types=1);

namespace App\State\Event;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\Pagination;
use ApiPlatform\State\ProviderInterface;
use App\Domain\Event\EventLifecycle;
use App\Entity\Enum\EventStatus;
use App\Entity\Event;
use App\Entity\EventManager;
use App\Entity\Venue;
use App\Security\Http\ApiProblemException;
use App\Security\Session\CurrentSession;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Lectures des évènements (26 opérations du domaine Event, aiguillées par `operationId`) et cible
 * des écritures. Le droit sur l'objet de l'URL est déjà vérifié par le voter (SEC-02) ; ce provider
 * ajoute ce que le voter ne voit pas : la cible désignée dans le corps (`venueId`, ROL-03), le
 * filtrage à la source des listes (SEC-03) et les conditions d'état des lectures publiques
 * (SEC-25), toujours par un 404.
 *
 * @implements ProviderInterface<object>
 */
final readonly class EventProvider implements ProviderInterface
{
    public function __construct(
        private EntityManagerInterface $em,
        private EventView $view,
        private EventStats $stats,
        private EventAccess $access,
        private CurrentSession $session,
        private Pagination $pagination,
        private ClockInterface $clock,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): object|array|null
    {
        $id = Api::operationId($operation);

        switch ($id) {
            case 'listMyEvents':
                $all = Api::flag($context, 'all');

                return Api::page($this->myEvents($context), fn (array $events): array => $this->view->summaries($events, $all ? $this->access->activeManagerCounts($events) : null), $this->pagination, $operation, $context);
            case 'listPublicEvents':
                return Api::page($this->publicEvents($context), fn (array $events): array => array_map($this->view->publicSummary(...), $events), $this->pagination, $operation, $context);
            case 'getPublicEvent':
                return $this->view->public($this->publishedBySlug($uriVariables['slug'] ?? null));
            case 'createEvent':
                // Jamais lu (POST sans variable d'URL) : le lieu du corps est autorisé par le voter EVENT_CREATE.
                return null;
            case 'removeEventManager':
                $manager = $this->em->find(EventManager::class, Api::uuid($uriVariables['id'] ?? null) ?? throw Api::notFound()) ?? throw Api::notFound();

                return new WriteTarget($manager->id->toRfc4122());
        }

        $event = $this->event($uriVariables['id'] ?? null);

        return match ($id) {
            'getEvent' => $this->view->forManager($event),
            'getEventPreview' => $this->view->public($event),
            'getEventContext' => $this->view->context($event, $this->session->requireUser()),
            'getEventDashboard' => $this->stats->dashboard($event),
            'listEventAlerts' => $this->stats->alerts($event),
            'getEventDisplayedMaps' => $this->view->displayedMaps($event),
            'getEventPublicationChecklist' => $this->view->checklist($event),
            'listEventManagers' => Api::page($this->access->managers($event), fn (array $rows): array => array_map($this->view->member(...), $rows), $this->pagination, $operation, $context),
            'changeEventVenue' => $this->changeVenueTarget($event, $context),
            default => new WriteTarget($event->id->toRfc4122()),
        };
    }

    public function event(mixed $id): Event
    {
        $uuid = Api::uuid($id) ?? throw Api::notFound();

        return $this->em->find(Event::class, $uuid) ?? throw Api::notFound();
    }

    /**
     * SEC-25 : brouillon et archivé répondent 404 à tous, gestionnaires compris.
     */
    public function publishedBySlug(mixed $slug): Event
    {
        if (!\is_string($slug) || '' === $slug) {
            throw Api::notFound();
        }

        return $this->em->getRepository(Event::class)->findOneBy(['slug' => $slug, 'status' => EventStatus::Published]) ?? throw Api::notFound();
    }

    /**
     * EVT-01, SEC-03 : les évènements gérés par le compte ; `all=true` (supervision, INST-06) est
     * réservé au super-administrateur avec second facteur.
     *
     * @param array<string, mixed> $context
     *
     * @return list<Event>
     */
    private function myEvents(array $context): array
    {
        $user = $this->session->requireUser();
        $qb = $this->em->createQueryBuilder()->select('e', 'v')->from(Event::class, 'e')->join('e.venue', 'v');
        if (Api::flag($context, 'all')) {
            if (!$this->access->isSuperAdmin($user)) {
                throw ApiProblemException::forbidden('super_admin_required', 'La supervision est réservée au super-administrateur.');
            }
        } else {
            $qb->andWhere(\sprintf('EXISTS (SELECT 1 FROM %s m WHERE m.event = e AND m.user = :user)', EventManager::class))->setParameter('user', $user);
        }

        $now = $this->clock->now();
        $scope = Api::request($context)->query->getString('scope');
        match ($scope) {
            EventLifecycle::UPCOMING => $qb->andWhere('e.status = :status AND e.endsAt > :now')->setParameter('status', EventStatus::Published)->setParameter('now', $now, Types::DATETIMETZ_IMMUTABLE),
            EventLifecycle::PAST => $qb->andWhere('e.status = :status AND e.endsAt <= :now')->setParameter('status', EventStatus::Published)->setParameter('now', $now, Types::DATETIMETZ_IMMUTABLE),
            EventLifecycle::DRAFT => $qb->andWhere('e.status = :status')->setParameter('status', EventStatus::Draft),
            EventLifecycle::ARCHIVED => $qb->andWhere('e.status = :status')->setParameter('status', EventStatus::Archived),
            default => null,
        };
        $qb->orderBy('e.startsAt', EventLifecycle::PAST === $scope || EventLifecycle::ARCHIVED === $scope ? 'DESC' : 'ASC')->addOrderBy('e.id', 'ASC');

        /** @var list<Event> $events */
        $events = $qb->getQuery()->getResult();

        return $events;
    }

    /**
     * PUB-01 : évènements publiés à venir (les plus proches d'abord), puis terminés (les plus
     * récents d'abord) ; ni brouillon ni archivé.
     *
     * @param array<string, mixed> $context
     *
     * @return list<Event>
     */
    private function publicEvents(array $context): array
    {
        $now = $this->clock->now();
        $period = Api::request($context)->query->getString('period');
        /** @var list<Event> $events */
        $events = $this->em->createQueryBuilder()
            ->select('e', 'v')->from(Event::class, 'e')->join('e.venue', 'v')
            ->where('e.status = :published')->setParameter('published', EventStatus::Published)
            ->orderBy('e.startsAt', 'ASC')->addOrderBy('e.id', 'ASC')
            ->getQuery()->getResult();

        $upcoming = [];
        $past = [];
        foreach ($events as $event) {
            if (EventLifecycle::isFinished($event->endsAt, $now)) {
                array_unshift($past, $event);
            } else {
                $upcoming[] = $event;
            }
        }

        return match ($period) {
            'upcoming' => $upcoming,
            'past' => $past,
            default => [...$upcoming, ...$past],
        };
    }

    /**
     * ROL-03, SEC-02 : le lieu désigné dans le corps est autorisé **avant** toute validation de la
     * charge — l'auteur doit en être gestionnaire ou organisateur autorisé (ou super-administrateur),
     * sinon le lieu répond 404. Un identifiant absent ou mal formé est laissé à la validation.
     *
     * @param array<string, mixed> $context
     */
    private function authorizeVenue(array $context): void
    {
        $venueId = Api::bodyField($context, 'venueId');
        $uuid = Api::uuid($venueId);
        if (null === $uuid) {
            return;
        }
        $venue = $this->em->find(Venue::class, $uuid);
        $user = $this->session->requireUser();
        if (null === $venue || !$this->access->canOrganizeAt($venue, $user)) {
            throw Api::notFound();
        }
    }

    /**
     * @param array<string, mixed> $context
     */
    private function changeVenueTarget(Event $event, array $context): WriteTarget
    {
        $this->authorizeVenue($context);

        return new WriteTarget($event->id->toRfc4122());
    }
}
