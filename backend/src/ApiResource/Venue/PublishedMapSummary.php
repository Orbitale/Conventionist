<?php

declare(strict_types=1);

namespace App\ApiResource\Venue;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\NotImplemented\NotImplementedProcessor;
use App\State\Venue\MapProvider;
use Symfony\Component\Uid\Uuid;

/**
 * Plan publié du lieu, proposé au choix d'un évènement (lecture bornée).
 */
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/venues/{id}/published-maps',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'listVenuePublishedMaps', tags: ['Venue'], summary: 'Plans publiés du lieu', description: 'Exigences : EVT-07, PLAN-11, SEC-21.'),
            paginationEnabled: false,
            security: Access::VENUE_READ,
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
final readonly class PublishedMapSummary
{
    public function __construct(
        public Uuid $id,
        public string $name,
        public Uuid $imageId,
        public int $imageWidth,
        public int $imageHeight,
        public int $elementCount,
    ) {
    }
}
