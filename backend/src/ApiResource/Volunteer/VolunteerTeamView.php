<?php

declare(strict_types=1);

namespace App\ApiResource\Volunteer;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\Volunteer\VolunteerOrganizationProvider;
use App\State\Volunteer\VolunteerTeamProcessor;
use Symfony\Component\Uid\Uuid;

/**
 * Équipe bénévole (GE ; RE en lecture).
 */
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/events/{id}/volunteer-teams',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'listVolunteerTeams', tags: ['Volunteer'], summary: 'Équipes bénévoles de l\'évènement', description: 'Exigences : BENO-01.'),
            paginationEnabled: false,
            security: Access::EVENT_VOLUNTEERS_READ,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/events/{id}/volunteer-teams',
            uriVariables: ['id'],
            input: VolunteerTeamInput::class,
            openapi: new Operation(operationId: 'createVolunteerTeam', tags: ['Volunteer'], summary: 'Créer une équipe', description: 'Exigences : BENO-01.'),
            security: Access::EVENT_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Put(
            uriTemplate: '/volunteer-teams/{id}',
            uriVariables: ['id'],
            input: UpdateVolunteerTeamInput::class,
            openapi: new Operation(operationId: 'updateVolunteerTeam', tags: ['Volunteer'], summary: 'Modifier une équipe', description: 'Exigences : BENO-01. Conflits (409) : stale_object.'),
            security: Access::VOLUNTEER_TEAM_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Delete(
            uriTemplate: '/volunteer-teams/{id}',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'deleteVolunteerTeam', tags: ['Volunteer'], summary: 'Supprimer une équipe (ses postes deviennent sans équipe après confirmation)', description: 'Exigences : BENO-01, RT-03. Conflits (409) : has_dependents.'),
            security: Access::VOLUNTEER_TEAM_MANAGE,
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
final readonly class VolunteerTeamView
{
    /**
     * @param list<TeamLeadName> $leads
     */
    public function __construct(
        public Uuid $id,
        public Uuid $eventId,
        public string $name,
        public string $color,
        #[ApiProperty(readableLink: true)]
        public array $leads,
        public int $postCount,
        public int $version,
        public ?string $description = null,
    ) {
    }
}
