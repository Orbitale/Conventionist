<?php

declare(strict_types=1);

namespace App\State\Instance;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\Pagination;
use ApiPlatform\State\Pagination\TraversablePaginator;
use ApiPlatform\State\ProviderInterface;
use App\ApiResource\Instance\AuditLogEntry;
use App\Entity\AuditLog;
use App\Security\Audit\AuditLogReader;
use App\Security\Http\ApiProblemException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Uid\Uuid;

/**
 * @implements ProviderInterface<AuditLogEntry>
 */
final readonly class AuditLogProvider implements ProviderInterface
{
    public function __construct(private AuditLogReader $reader, private Pagination $pagination)
    {
    }

    /**
     * @return TraversablePaginator<AuditLogEntry>
     */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): TraversablePaginator
    {
        $request = $context['request'] ?? null;
        \assert($request instanceof Request);
        $actor = $request->query->get('actor');
        if (null !== $actor && !Uuid::isValid((string) $actor)) {
            throw ApiProblemException::badRequest('invalid_parameter', 'Paramètre « actor » invalide.');
        }

        $limit = $this->pagination->getLimit($operation, $context);
        [$entries, $total] = $this->reader->page([
            'from' => self::date($request, 'from'),
            'to' => self::date($request, 'to'),
            'action' => $request->query->getString('action'),
            'actor' => null === $actor ? null : Uuid::fromString((string) $actor),
        ], $this->pagination->getOffset($operation, $context), $limit);

        $views = array_map(static fn (AuditLog $e): AuditLogEntry => new AuditLogEntry(
            $e->getId()->toRfc4122(),
            $e->getOccurredAt(),
            $e->getAction(),
            $e->getActor()?->getId()->toRfc4122(),
            null !== $e->getActor() && !$e->getActor()->isDeleted() ? $e->getActor()->getDisplayName() : $e->getActorPseudonym(),
            $e->getSessionId()?->toRfc4122(),
            $e->getObjectType(),
            $e->getObjectId(),
            $e->getScopeType(),
            $e->getScopeId()?->toRfc4122(),
            $e->getClientAddress(),
            $e->getData(),
            $e->getOccurrences(),
        ), $entries);

        return new TraversablePaginator(new \ArrayIterator($views), $this->pagination->getPage($context), $limit, $total);
    }

    public static function date(Request $request, string $name): ?\DateTimeImmutable
    {
        $value = $request->query->get($name);
        if (null === $value || '' === $value) {
            return null;
        }
        try {
            return new \DateTimeImmutable((string) $value);
        } catch (\Exception) {
            throw ApiProblemException::badRequest('invalid_parameter', \sprintf('Paramètre « %s » invalide.', $name));
        }
    }
}
