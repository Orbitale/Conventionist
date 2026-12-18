<?php

declare(strict_types=1);

namespace App\ApiResource\Schedule;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\ApiResource\Common\TimeRange;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\Schedule\ScheduleProvider;
use App\State\Schedule\TimeSlotProcessor;
use Symfony\Component\Uid\Uuid;

/**
 * Créneau du programme, vide ou pourvu.
 */
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/events/{id}/time-slots',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'listEventTimeSlots', tags: ['Schedule'], summary: 'Créneaux d\'un jour (non paginé, 500 au plus)', description: 'Exigences : PROG-01, PROP-07, HL-05.'),
            paginationEnabled: false,
            security: Access::EVENT_READ,
            extraProperties: Deny::AS_NOT_FOUND,
            parameters: ['day' => new QueryParameter(schema: ['type' => 'string', 'format' => 'date'], required: true), 'locationId' => new QueryParameter(schema: ['type' => 'string', 'format' => 'uuid']), 'state' => new QueryParameter(schema: ['type' => 'string', 'enum' => ['empty', 'filled']])],
        ),
        new Get(
            uriTemplate: '/time-slots/{id}',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'getTimeSlot', tags: ['Schedule'], summary: 'Lire un créneau', description: 'Exigences : PROG-04.'),
            security: Access::TIME_SLOT_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/events/{id}/time-slots',
            uriVariables: ['id'],
            input: CreateTimeSlotInput::class,
            openapi: new Operation(operationId: 'createTimeSlot', tags: ['Schedule'], summary: 'Créer un créneau', description: 'Exigences : PROG-02, PROG-R1, PROG-R2, PROG-R3, SEC-07, SEC-14. Conflits (409) : slot_overlap.'),
            security: Access::EVENT_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Put(
            uriTemplate: '/time-slots/{id}',
            uriVariables: ['id'],
            input: UpdateTimeSlotInput::class,
            openapi: new Operation(operationId: 'updateTimeSlot', tags: ['Schedule'], summary: 'Modifier un créneau (emplacement, horaires, options)', description: 'Exigences : PROG-04, PROG-08. Conflits (409) : slot_overlap, assignment_overlap, session_started, stale_object.'),
            security: Access::TIME_SLOT_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Delete(
            uriTemplate: '/time-slots/{id}',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'deleteTimeSlot', tags: ['Schedule'], summary: 'Supprimer un créneau vide', description: 'Exigences : PROG-10. Conflits (409) : slot_filled.'),
            security: Access::TIME_SLOT_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: ScheduleProvider::class,
    processor: TimeSlotProcessor::class,
    strictQueryParameterValidation: true,
)]
final readonly class TimeSlotForManager
{
    /**
     * @param list<TimeRange> $otherEventOverlaps
     */
    public function __construct(
        public Uuid $id,
        public Uuid $eventId,
        public Uuid $locationId,
        public \DateTimeImmutable $startsAt,
        public \DateTimeImmutable $endsAt,
        public bool $exclusive,
        public bool $proposable,
        /** Avertissement « emplacement occupé par un autre évènement de … à … », sans nom ni détail (SEC-21). */
        public array $otherEventOverlaps,
        public int $version,
        public ?string $equipment = null,
        public ?SlotSession $session = null,
    ) {
    }
}
