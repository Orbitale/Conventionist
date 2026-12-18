<?php

declare(strict_types=1);

namespace App\State\Activity;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\Pagination;
use ApiPlatform\State\ProviderInterface;
use App\Entity\Activity;
use App\Entity\ActivityHost;
use App\Entity\ActivityUpdateRequest;
use App\Entity\Enum\RequestStatus;
use App\Entity\Event;
use App\Security\Session\CurrentSession;
use App\State\Event\Api;
use App\State\Event\WriteTarget;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Lectures des activités et de leurs demandes de mise à jour (PROP-01, PROP-14), et cible des
 * écritures. Le droit sur l'objet de l'URL est vérifié par le voter.
 *
 * @implements ProviderInterface<object>
 */
final readonly class ActivityProvider implements ProviderInterface
{
    public function __construct(
        private EntityManagerInterface $em,
        private ActivityReader $activities,
        private ActivityView $view,
        private CurrentSession $session,
        private Pagination $pagination,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): object|array|null
    {
        $target = $uriVariables['id'] ?? null;

        return match (Api::operationId($operation)) {
            'listMyActivities' => Api::page($this->activities->activitiesOf($this->session->requireUser()), fn (array $page): array => $this->view->mine($page, $this->session->requireUser()), $this->pagination, $operation, $context),
            'getActivity' => $this->view->mine([$this->find(Activity::class, $target)], $this->session->requireUser())[0],
            'listMyActivityUpdateRequests' => Api::page($this->em->getRepository(ActivityUpdateRequest::class)->findBy(['activity' => $this->find(Activity::class, $target)], ['createdAt' => 'DESC', 'id' => 'DESC']), fn (array $page): array => array_map($this->view->myUpdateRequest(...), $page), $this->pagination, $operation, $context),
            'listActivityUpdateRequests' => Api::page($this->eventRequests($this->find(Event::class, $target), $context), fn (array $page): array => array_map($this->view->updateRequest(...), $page), $this->pagination, $operation, $context),
            'createActivity' => null,
            'updateActivity', 'deleteActivity' => new WriteTarget($this->find(Activity::class, $target)->id->toRfc4122()),
            'removeActivityHost' => new WriteTarget($this->find(ActivityHost::class, $target)->id->toRfc4122()),
            default => new WriteTarget($this->find(ActivityUpdateRequest::class, $target)->id->toRfc4122()),
        };
    }

    /**
     * @param array<string, mixed> $context
     *
     * @return list<ActivityUpdateRequest> ouvertes d'abord par défaut, plus anciennes en tête
     */
    private function eventRequests(Event $event, array $context): array
    {
        $criteria = ['event' => $event];
        $status = RequestStatus::tryFrom(Api::request($context)->query->getString('status'));
        if (null !== $status) {
            $criteria['status'] = $status;
        }
        $requests = $this->em->getRepository(ActivityUpdateRequest::class)->findBy($criteria, ['createdAt' => 'ASC', 'id' => 'ASC']);
        usort($requests, static fn (ActivityUpdateRequest $a, ActivityUpdateRequest $b): int => (RequestStatus::Open === $a->status ? 0 : 1) <=> (RequestStatus::Open === $b->status ? 0 : 1));

        return $requests;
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
