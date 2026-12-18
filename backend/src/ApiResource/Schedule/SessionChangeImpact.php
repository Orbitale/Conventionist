<?php

declare(strict_types=1);

namespace App\ApiResource\Schedule;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\Schedule\ScheduleProvider;

/**
 * Personnes concernées par une modification, un déplacement ou une annulation (confirmations
 * de PROG-04, PROG-08, PROG-09).
 */
#[ApiResource(
    operations: [
        new Get(
            uriTemplate: '/sessions/{id}/impact',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'getSessionChangeImpact', tags: ['Schedule'], summary: 'Inscrits et créneaux bénévoles liés à une séance', description: 'Exigences : PROG-04, PROG-08, PROG-09.'),
            security: Access::SESSION_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: ScheduleProvider::class,
    strictQueryParameterValidation: true,
)]
final readonly class SessionChangeImpact
{
    /**
     * @param list<LinkedShiftImpact> $linkedShifts
     */
    public function __construct(
        public int $registrationCount,
        public int $attendeeCount,
        public array $linkedShifts,
    ) {
    }
}
