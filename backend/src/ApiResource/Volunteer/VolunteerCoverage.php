<?php

declare(strict_types=1);

namespace App\ApiResource\Volunteer;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\NotImplemented\NotImplementedProcessor;
use App\State\Volunteer\VolunteerOrganizationProvider;

/**
 * Couverture bénévole (BENO-04) : « avons-nous assez de monde ? ».
 */
#[ApiResource(
    operations: [
        new Get(
            uriTemplate: '/events/{id}/volunteer-coverage',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'getVolunteerCoverage', tags: ['Volunteer'], summary: 'Couverture bénévole de l\'évènement', description: 'Exigences : BENO-04, EVT-03.'),
            security: Access::EVENT_VOLUNTEERS_READ,
            extraProperties: Deny::AS_NOT_FOUND,
            parameters: ['team' => new QueryParameter(schema: ['type' => 'string', 'format' => 'uuid']), 'day' => new QueryParameter(schema: ['type' => 'string', 'format' => 'date'])],
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: VolunteerOrganizationProvider::class,
    processor: NotImplementedProcessor::class,
    strictQueryParameterValidation: true,
)]
final readonly class VolunteerCoverage
{
    /**
     * @param list<UnderstaffedShift> $understaffedShifts
     * @param list<CoverageSlice>     $slices
     */
    public function __construct(
        /** Σ manque × durée, en heures à 2 décimales. */
        public float $hoursToFill,
        /** Triés par début croissant puis manque décroissant, créneaux terminés exclus. */
        public array $understaffedShifts,
        public array $slices,
    ) {
    }
}
