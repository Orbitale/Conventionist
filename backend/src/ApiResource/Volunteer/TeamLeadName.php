<?php

declare(strict_types=1);

namespace App\ApiResource\Volunteer;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\Volunteer\VolunteerOrganizationProvider;
use App\State\Volunteer\VolunteerTeamProcessor;
use Symfony\Component\Uid\Uuid;

/**
 * Responsable d'équipe : nom affiché seulement.
 */
#[ApiResource(
    operations: [
        new Delete(
            uriTemplate: '/team-leads/{id}',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'removeTeamLead', tags: ['Volunteer'], summary: 'Retirer un responsable d\'équipe', description: 'Exigences : BENO-01, ROL-04.'),
            security: Access::TEAM_LEAD_REMOVE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: VolunteerOrganizationProvider::class,
    processor: VolunteerTeamProcessor::class,
    strictQueryParameterValidation: true,
)]
final readonly class TeamLeadName
{
    public function __construct(
        public Uuid $id,
        public string $displayName,
    ) {
    }
}
