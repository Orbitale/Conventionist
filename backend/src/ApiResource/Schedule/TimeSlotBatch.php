<?php

declare(strict_types=1);

namespace App\ApiResource\Schedule;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\Schedule\ScheduleProvider;
use App\State\Schedule\TimeSlotProcessor;

/**
 * Résultat ou aperçu (`dryRun=true`) d'une création en série.
 */
#[ApiResource(
    operations: [
        new Post(
            uriTemplate: '/events/{id}/time-slots/batch',
            uriVariables: ['id'],
            status: 200,
            input: CreateTimeSlotBatchInput::class,
            openapi: new Operation(operationId: 'createTimeSlotBatch', tags: ['Schedule'], summary: 'Créer des créneaux en série', description: 'Exigences : PROG-03.'),
            security: Access::EVENT_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
            parameters: ['dryRun' => new QueryParameter(schema: ['type' => 'boolean'])],
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: ScheduleProvider::class,
    processor: TimeSlotProcessor::class,
    strictQueryParameterValidation: true,
)]
final readonly class TimeSlotBatch
{
    /**
     * @param list<PlannedSlot> $created
     * @param list<PlannedSlot> $skipped
     */
    public function __construct(
        public bool $applied,
        public array $created,
        /** Créneaux en conflit, ignorés. */
        public array $skipped,
    ) {
    }
}
