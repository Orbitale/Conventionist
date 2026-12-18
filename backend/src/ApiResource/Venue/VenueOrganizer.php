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
 * Organisateur autorisé d'un lieu (audience GL).
 */
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/venues/{id}/authorized-organizers',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'listVenueAuthorizedOrganizers', tags: ['Venue'], summary: 'Organisateurs autorisés du lieu', description: 'Exigences : LIEU-11.'),
            security: Access::VENUE_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
            headers: Strict::NO_OFFLINE_CACHE,
        ),
        new Delete(
            uriTemplate: '/venue-authorized-organizers/{id}',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'removeVenueAuthorizedOrganizer', tags: ['Venue'], summary: 'Retirer un organisateur autorisé', description: 'Exigences : LIEU-11.'),
            security: Access::VENUE_ORGANIZER_REMOVE,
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
final readonly class VenueOrganizer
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
