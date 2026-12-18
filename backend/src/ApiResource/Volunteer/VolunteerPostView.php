<?php

declare(strict_types=1);

namespace App\ApiResource\Volunteer;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\ApiResource\Common\MovePositionInput;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\Volunteer\VolunteerOrganizationProvider;
use App\State\Volunteer\VolunteerPostProcessor;
use Symfony\Component\Uid\Uuid;

/**
 * Poste bénévole, consignes comprises (GE ; RE pour son équipe).
 */
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/events/{id}/volunteer-posts',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'listVolunteerPosts', tags: ['Volunteer'], summary: 'Postes bénévoles de l\'évènement', description: 'Exigences : BENO-01, BENO-R1, BENO-R4.'),
            paginationEnabled: false,
            security: Access::EVENT_VOLUNTEERS_READ,
            extraProperties: Deny::AS_NOT_FOUND,
            parameters: ['teamId' => new QueryParameter(schema: ['type' => 'string', 'format' => 'uuid'])],
        ),
        new Post(
            uriTemplate: '/events/{id}/volunteer-posts',
            uriVariables: ['id'],
            input: VolunteerPostInput::class,
            openapi: new Operation(operationId: 'createVolunteerPost', tags: ['Volunteer'], summary: 'Créer un poste', description: 'Exigences : BENO-01, SEC-07.'),
            security: Access::VOLUNTEER_POST_CREATE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Put(
            uriTemplate: '/volunteer-posts/{id}',
            uriVariables: ['id'],
            input: UpdateVolunteerPostInput::class,
            openapi: new Operation(operationId: 'updateVolunteerPost', tags: ['Volunteer'], summary: 'Modifier un poste', description: 'Exigences : BENO-01, SEC-07. Conflits (409) : stale_object.'),
            security: Access::VOLUNTEER_POST_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/volunteer-posts/{id}/move',
            uriVariables: ['id'],
            status: 200,
            input: MovePositionInput::class,
            openapi: new Operation(operationId: 'moveVolunteerPost', tags: ['Volunteer'], summary: 'Réordonner un poste', description: 'Exigences : BENO-01. Conflits (409) : stale_object.'),
            security: Access::VOLUNTEER_POST_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Delete(
            uriTemplate: '/volunteer-posts/{id}',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'deleteVolunteerPost', tags: ['Volunteer'], summary: 'Supprimer un poste sans créneau', description: 'Exigences : BENO-01, RT-03. Conflits (409) : has_dependents.'),
            security: Access::VOLUNTEER_POST_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: VolunteerOrganizationProvider::class,
    processor: VolunteerPostProcessor::class,
    strictQueryParameterValidation: true,
)]
final readonly class VolunteerPostView
{
    public function __construct(
        public Uuid $id,
        public Uuid $eventId,
        public string $name,
        public bool $public,
        public int $position,
        public int $shiftCount,
        public int $version,
        public ?Uuid $teamId = null,
        public ?string $publicDescription = null,
        public ?string $instructions = null,
        public ?string $desiredSkills = null,
        public ?Uuid $locationId = null,
        public ?string $locationFullName = null,
        public ?string $freeLocation = null,
    ) {
    }
}
