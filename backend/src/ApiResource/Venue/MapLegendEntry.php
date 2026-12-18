<?php

declare(strict_types=1);

namespace App\ApiResource\Venue;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\Entity\Enum\LocationType;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\NotImplemented\NotImplementedProcessor;
use App\State\Venue\MapProvider;
use Symfony\Component\Uid\Uuid;

/**
 * Ligne de légende (PLAN-09).
 */
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/maps/{id}/legend',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'listMapLegend', tags: ['Venue'], summary: 'Légende d\'un plan, triée par numéro', description: 'Exigences : PLAN-09, PLAN-10.'),
            paginationEnabled: false,
            security: Access::MAP_READ,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: MapProvider::class,
    processor: NotImplementedProcessor::class,
    strictQueryParameterValidation: true,
)]
final readonly class MapLegendEntry
{
    public function __construct(
        public int $number,
        public Uuid $elementId,
        public Uuid $locationId,
        public string $fullName,
        public LocationType $type,
    ) {
    }
}
