<?php

declare(strict_types=1);

namespace App\ApiResource\Venue;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\Security\Http\Strict;
use App\State\NotImplemented\NotImplementedProcessor;
use App\State\Venue\MapProvider;
use Symfony\Component\Uid\Uuid;

/**
 * Plan affiché par un évènement publié.
 */
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/public/events/{slug}/maps',
            uriVariables: ['slug'],
            openapi: new Operation(operationId: 'listPublicEventMaps', tags: ['Venue'], summary: 'Plans affichés par un évènement publié, dans l\'ordre choisi', description: 'Exigences : PUB-02, PLAN-11, PLAN-12, HL-05.'),
            paginationEnabled: false,
            security: Access::PUBLIC,
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: MapProvider::class,
    processor: NotImplementedProcessor::class,
    strictQueryParameterValidation: true,
)]
final readonly class PublicMapSummary
{
    public function __construct(
        public Uuid $id,
        public string $name,
        public Uuid $imageId,
        public int $imageWidth,
        public int $imageHeight,
        public int $position,
    ) {
    }
}
