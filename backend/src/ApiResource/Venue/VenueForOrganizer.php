<?php

declare(strict_types=1);

namespace App\ApiResource\Venue;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\NotImplemented\NotImplementedProcessor;
use App\State\Venue\VenueProvider;
use Symfony\Component\Uid\Uuid;

/**
 * Lecture bornée d'un lieu (SEC-21) : GE et organisateur autorisé.
 */
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/organizable-venues',
            openapi: new Operation(operationId: 'listOrganizableVenues', tags: ['Venue'], summary: 'Lieux sur lesquels le compte peut créer un évènement', description: 'Exigences : EVT-02, ROL-03, LIEU-11.'),
            security: Access::USER,
        ),
        new Get(
            uriTemplate: '/venues/{id}/overview',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'getVenueOverview', tags: ['Venue'], summary: 'Lecture bornée d\'un lieu', description: 'Exigences : SEC-21, EVT-04.'),
            security: Access::VENUE_READ,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: VenueProvider::class,
    processor: NotImplementedProcessor::class,
    strictQueryParameterValidation: true,
)]
final readonly class VenueForOrganizer
{
    public function __construct(
        public Uuid $id,
        public string $name,
        public string $address,
        public ?string $city = null,
        public ?string $accessInfo = null,
        public ?string $accessibilityInfo = null,
    ) {
    }
}
