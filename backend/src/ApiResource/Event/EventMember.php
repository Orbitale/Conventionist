<?php

declare(strict_types=1);

namespace App\ApiResource\Event;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\Event\EventExtrasProcessor;
use App\State\Event\EventProvider;
use Symfony\Component\Uid\Uuid;

/**
 * Gestionnaire d'un évènement (audience GE : e-mail visible, annexe B).
 */
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/events/{id}/managers',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'listEventManagers', tags: ['Event'], summary: 'Gestionnaires de l\'évènement', description: 'Exigences : EVT-08.'),
            security: Access::EVENT_READ,
            extraProperties: Deny::AS_NOT_FOUND,
            headers: Strict::NO_OFFLINE_CACHE,
        ),
        new Delete(
            uriTemplate: '/event-managers/{id}',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'removeEventManager', tags: ['Event'], summary: 'Retirer un gestionnaire de l\'évènement', description: 'Exigences : EVT-08, ROL-04, SEC-24. Conflits (409) : last_manager, manager_too_recent.'),
            security: Access::EVENT_MANAGER_REMOVE,
            extraProperties: Deny::AS_NOT_FOUND,
            headers: Strict::NO_OFFLINE_CACHE,
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: EventProvider::class,
    processor: EventExtrasProcessor::class,
    strictQueryParameterValidation: true,
)]
final readonly class EventMember
{
    public function __construct(
        public Uuid $id,
        public Uuid $userId,
        public string $displayName,
        public string $email,
        public \DateTimeImmutable $addedAt,
    ) {
    }
}
