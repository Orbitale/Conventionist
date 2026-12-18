<?php

declare(strict_types=1);

namespace App\State\Instance;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\Pagination;
use ApiPlatform\State\Pagination\TraversablePaginator;
use ApiPlatform\State\ProviderInterface;
use App\ApiResource\Instance\ScopedAuditLogEntry;
use App\Entity\AuditLog;
use App\Security\Audit\AuditLogReader;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Uid\Uuid;

/**
 * L'accès à l'objet est décidé par la règle de l'opération (voter du domaine sur `{id}`) ; ici on
 * ne lit que les entrées dont le périmètre est cet objet.
 *
 * @implements ProviderInterface<ScopedAuditLogEntry>
 */
final readonly class ScopedAuditLogProvider implements ProviderInterface
{
    public function __construct(private AuditLogReader $reader, private Pagination $pagination)
    {
    }

    /**
     * @return TraversablePaginator<ScopedAuditLogEntry>
     */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): TraversablePaginator
    {
        $request = $context['request'] ?? null;
        \assert($request instanceof Request);
        $id = $uriVariables['id'] ?? null;
        $scope = $operation->getExtraProperties()['audit_scope'] ?? null;
        if (!\is_string($id) || !Uuid::isValid($id) || !\is_string($scope)) {
            throw new NotFoundHttpException('Not Found');
        }

        $limit = $this->pagination->getLimit($operation, $context);
        [$entries, $total] = $this->reader->page([
            'from' => AuditLogProvider::date($request, 'from'),
            'to' => AuditLogProvider::date($request, 'to'),
            'action' => $request->query->getString('action'),
            'scopeType' => $scope,
            'scopeId' => Uuid::fromString($id),
        ], $this->pagination->getOffset($operation, $context), $limit);

        $views = array_map(static fn (AuditLog $e): ScopedAuditLogEntry => new ScopedAuditLogEntry(
            $e->getId()->toRfc4122(),
            $e->getOccurredAt(),
            $e->getAction(),
            null !== $e->getActor() && !$e->getActor()->isDeleted() ? $e->getActor()->getDisplayName() : $e->getActorPseudonym(),
            $e->getObjectType(),
            $e->getObjectId(),
            $e->getData(),
        ), $entries);

        return new TraversablePaginator(new \ArrayIterator($views), $this->pagination->getPage($context), $limit, $total);
    }
}
