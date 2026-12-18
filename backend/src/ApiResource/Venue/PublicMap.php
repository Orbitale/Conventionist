<?php

declare(strict_types=1);

namespace App\ApiResource\Venue;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\Security\Http\Strict;
use App\State\NotImplemented\NotImplementedProcessor;
use App\State\Venue\MapProvider;
use Symfony\Component\Uid\Uuid;

/**
 * Plan public interactif : éléments, légende et liens vers le programme des emplacements.
 */
#[ApiResource(
    operations: [
        new Get(
            uriTemplate: '/public/events/{slug}/maps/{mapId}',
            uriVariables: ['slug', 'mapId'],
            openapi: new Operation(operationId: 'getPublicEventMap', tags: ['Venue'], summary: 'Plan public d\'un évènement avec ses éléments', description: 'Exigences : PLAN-09, PLAN-12, PUB-06, SEC-25.'),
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
final readonly class PublicMap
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
        /** Faux tant que le programme n'est pas publié : aucun lien vers le programme (EVT-14). */
        public bool $scheduleLinks,
        public array $elements,
    ) {
    }
}
