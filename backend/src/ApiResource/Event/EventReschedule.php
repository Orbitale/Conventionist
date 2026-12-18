<?php

declare(strict_types=1);

namespace App\ApiResource\Event;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\Event\EventExtrasProcessor;
use App\State\Event\EventProvider;

/**
 * Résultat ou aperçu (`dryRun=true`) d'un changement de dates.
 */
#[ApiResource(
    operations: [
        new Post(
            uriTemplate: '/events/{id}/reschedule',
            uriVariables: ['id'],
            status: 200,
            input: RescheduleEventInput::class,
            openapi: new Operation(operationId: 'rescheduleEvent', tags: ['Event'], summary: 'Modifier les dates et le fuseau d\'un évènement', description: 'Exigences : EVT-09, EVT-04, RT-01. Conflits (409) : slots_out_of_range, timezone_locked, stale_object.'),
            security: Access::EVENT_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
            parameters: ['dryRun' => new QueryParameter(schema: ['type' => 'boolean'])],
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: EventProvider::class,
    processor: EventExtrasProcessor::class,
    strictQueryParameterValidation: true,
)]
final readonly class EventReschedule
{
    /**
     * @param list<ShiftWarning> $shiftWarnings
     */
    public function __construct(
        public bool $applied,
        /** Créneaux bénévoles à plus de 7 jours des nouvelles dates (avertissement, non bloquant). */
        public array $shiftWarnings,
    ) {
    }
}
