<?php

declare(strict_types=1);

namespace App\ApiResource\Schedule;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\Security\Http\Strict;
use App\State\Schedule\ScheduleProvider;
use Symfony\Component\Uid\Uuid;

/**
 * Élément de « Mon programme » : inscription, séance animée ou créneau bénévole.
 */
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/me/schedule',
            openapi: new Operation(operationId: 'listMySchedule', tags: ['Schedule'], summary: 'Mon programme : inscriptions, séances animées et créneaux bénévoles', description: 'Exigences : PUB-08, HL-05.'),
            security: Access::USER,
            parameters: ['eventId' => new QueryParameter(schema: ['type' => 'string', 'format' => 'uuid'])],
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: ScheduleProvider::class,
    strictQueryParameterValidation: true,
)]
final readonly class MyScheduleItem
{
    public function __construct(
        /** `registration`, `hosting`, `volunteering`. */
        public string $kind,
        public Uuid $id,
        public Uuid $eventId,
        public string $eventName,
        public string $title,
        public \DateTimeImmutable $startsAt,
        public \DateTimeImmutable $endsAt,
        public string $status,
        public string $timezone,
        public ?string $locationFullName = null,
    ) {
    }
}
