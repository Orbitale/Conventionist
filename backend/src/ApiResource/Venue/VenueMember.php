<?php

declare(strict_types=1);

namespace App\ApiResource\Venue;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\Venue\VenueMemberProcessor;
use App\State\Venue\VenueMemberProvider;
use Symfony\Component\Uid\Uuid;

/**
 * Gestionnaire d'un lieu (audience GL : e-mail visible, annexe B).
 */
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/venues/{id}/managers',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'listVenueManagers', tags: ['Venue'], summary: 'Gestionnaires du lieu', description: 'Exigences : LIEU-07.'),
            security: Access::VENUE_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
            headers: Strict::NO_OFFLINE_CACHE,
        ),
        new Delete(
            uriTemplate: '/venue-managers/{id}',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'removeVenueManager', tags: ['Venue'], summary: 'Retirer un gestionnaire du lieu', description: 'Exigences : LIEU-07, ROL-04, SEC-24. Conflits (409) : last_manager, manager_too_recent.'),
            security: Access::VENUE_MANAGER_REMOVE,
            extraProperties: Deny::AS_NOT_FOUND,
            headers: Strict::NO_OFFLINE_CACHE,
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: VenueMemberProvider::class,
    processor: VenueMemberProcessor::class,
    strictQueryParameterValidation: true,
)]
final readonly class VenueMember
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
