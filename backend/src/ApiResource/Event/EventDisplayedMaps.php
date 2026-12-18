<?php

declare(strict_types=1);

namespace App\ApiResource\Event;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Put;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\Event\EventExtrasProcessor;
use App\State\Event\EventProvider;
use Symfony\Component\Uid\Uuid;

/**
 * Plans affichés par l'évènement, dans l'ordre (EVT-07).
 */
#[ApiResource(
    operations: [
        new Get(
            uriTemplate: '/events/{id}/displayed-maps',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'getEventDisplayedMaps', tags: ['Event'], summary: 'Plans affichés par l\'évènement', description: 'Exigences : EVT-07.'),
            security: Access::EVENT_READ,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Put(
            uriTemplate: '/events/{id}/displayed-maps',
            uriVariables: ['id'],
            input: SetEventDisplayedMapsInput::class,
            openapi: new Operation(operationId: 'setEventDisplayedMaps', tags: ['Event'], summary: 'Choisir et ordonner les plans affichés', description: 'Exigences : EVT-07, PLAN-11, SEC-07. Conflits (409) : stale_object.'),
            security: Access::EVENT_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: EventProvider::class,
    processor: EventExtrasProcessor::class,
    strictQueryParameterValidation: true,
)]
final readonly class EventDisplayedMaps
{
    /**
     * @param list<Uuid> $mapIds
     */
    public function __construct(
        public Uuid $id,
        public array $mapIds,
        /** Version de l'évènement. */
        public int $version,
    ) {
    }
}
