<?php

declare(strict_types=1);

namespace App\ApiResource\Venue;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\NotImplemented\NotImplementedProcessor;
use App\State\Venue\MapProvider;
use Symfony\Component\Uid\Uuid;

/**
 * Plan en lecture seule avec ses éléments (GL ; GE et organisateur autorisé pour un plan
 * publié).
 */
#[ApiResource(
    operations: [
        new Get(
            uriTemplate: '/maps/{id}/view',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'getMapView', tags: ['Venue'], summary: 'Plan et éléments en lecture seule (export PNG, impression)', description: 'Exigences : PLAN-10, SEC-21.'),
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
final readonly class MapView
{
    /**
     * @param list<MapViewElement> $elements
     */
    public function __construct(
        public Uuid $id,
        public string $name,
        public Uuid $imageId,
        public int $imageWidth,
        public int $imageHeight,
        public array $elements,
    ) {
    }
}
