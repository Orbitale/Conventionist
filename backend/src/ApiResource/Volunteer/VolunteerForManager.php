<?php

declare(strict_types=1);

namespace App\ApiResource\Volunteer;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\OpenApi\Model\MediaType;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\Response;
use App\ApiResource\Common\Access;
use App\ApiResource\Common\MessageVersionInput;
use App\ApiResource\Common\TimeRange;
use App\Entity\Enum\VolunteerOrigin;
use App\Entity\Enum\VolunteerStatus;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\Volunteer\VolunteerOrganizationProvider;
use App\State\Volunteer\VolunteerSheetProcessor;
use Symfony\Component\Uid\Uuid;

/**
 * Fiche bénévole complète (GE, SA ; `X-Offline-Cache: deny`). `internalNotes` est absent quand
 * le demandeur consulte sa propre fiche.
 */
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/events/{id}/volunteers',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'listEventVolunteers', tags: ['Volunteer'], summary: 'Candidatures et fiches bénévoles d\'un évènement', description: 'Exigences : BENO-05, BENO-09.'),
            security: Access::EVENT_READ,
            extraProperties: Deny::AS_NOT_FOUND,
            headers: Strict::NO_OFFLINE_CACHE,
            parameters: ['status' => new QueryParameter(schema: ['type' => 'string', 'enum' => ['pending_confirmation', 'pending', 'accepted', 'declined', 'withdrawn']]), 'teamId' => new QueryParameter(schema: ['type' => 'string', 'format' => 'uuid']), 'postId' => new QueryParameter(schema: ['type' => 'string', 'format' => 'uuid']), 'unassigned' => new QueryParameter(schema: ['type' => 'boolean']), 'search' => new QueryParameter(schema: ['type' => 'string'])],
        ),
        new Get(
            uriTemplate: '/volunteers/{id}',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'getVolunteer', tags: ['Volunteer'], summary: 'Fiche bénévole', description: 'Exigences : BENO-09.'),
            security: Access::VOLUNTEER_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
            headers: Strict::NO_OFFLINE_CACHE,
        ),
        new Post(
            uriTemplate: '/events/{id}/volunteers',
            uriVariables: ['id'],
            input: AddVolunteerManuallyInput::class,
            openapi: new Operation(operationId: 'addVolunteerManually', tags: ['Volunteer'], summary: 'Ajouter un bénévole à la main', description: 'Exigences : BENO-08, SEC-22, NOTIF-09.'),
            security: Access::EVENT_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
            headers: Strict::NO_OFFLINE_CACHE,
        ),
        new Put(
            uriTemplate: '/volunteers/{id}',
            uriVariables: ['id'],
            input: UpdateVolunteerInput::class,
            openapi: new Operation(operationId: 'updateVolunteer', tags: ['Volunteer'], summary: 'Modifier une fiche bénévole (coordonnées, compétences, notes internes)', description: 'Exigences : BENO-09. Conflits (409) : stale_object.'),
            security: Access::VOLUNTEER_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
            headers: Strict::NO_OFFLINE_CACHE,
        ),
        new Post(
            uriTemplate: '/volunteers/{id}/accept',
            uriVariables: ['id'],
            status: 200,
            input: MessageVersionInput::class,
            openapi: new Operation(operationId: 'acceptVolunteer', tags: ['Volunteer'], summary: 'Accepter une candidature, avec un message facultatif pour la personne', description: 'Exigences : BENO-05, NOTIF-05. Conflits (409) : invalid_state, stale_object.'),
            security: Access::VOLUNTEER_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
            headers: Strict::NO_OFFLINE_CACHE,
        ),
        new Post(
            uriTemplate: '/volunteers/{id}/decline',
            uriVariables: ['id'],
            status: 200,
            input: VolunteerDecisionInput::class,
            openapi: new Operation(operationId: 'declineVolunteer', tags: ['Volunteer'], summary: 'Refuser une candidature (retire ses affectations non pointées après confirmation)', description: 'Exigences : BENO-05, NOTIF-05. Conflits (409) : confirmation_required, invalid_state, stale_object.'),
            security: Access::VOLUNTEER_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
            headers: Strict::NO_OFFLINE_CACHE,
        ),
        new Post(
            uriTemplate: '/volunteers/{id}/reset',
            uriVariables: ['id'],
            status: 200,
            input: VolunteerDecisionInput::class,
            openapi: new Operation(operationId: 'resetVolunteer', tags: ['Volunteer'], summary: 'Remettre une candidature en attente', description: 'Exigences : BENO-05, NOTIF-05. Conflits (409) : confirmation_required, invalid_state, stale_object.'),
            security: Access::VOLUNTEER_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
            headers: Strict::NO_OFFLINE_CACHE,
        ),
        new Delete(
            uriTemplate: '/volunteers/{id}',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'deleteVolunteer', tags: ['Volunteer'], summary: 'Supprimer une fiche créée à la main sans affectation', description: 'Exigences : BENO-08, RT-03. Conflits (409) : has_dependents.'),
            security: Access::VOLUNTEER_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
            headers: Strict::NO_OFFLINE_CACHE,
        ),
        new Get(
            uriTemplate: '/events/{id}/exports/volunteers',
            uriVariables: ['id'],
            outputFormats: ['csv' => ['text/csv']],
            output: false,
            openapi: new Operation(operationId: 'exportEventVolunteers', tags: ['Volunteer'], responses: ['200' => new Response(description: 'Fichier', content: new \ArrayObject(['text/csv' => new MediaType(schema: new \ArrayObject(['type' => 'string', 'format' => 'binary']))]))], summary: 'Export CSV des bénévoles', description: 'Exigences : BENO-12, SEC-08, SEC-12.'),
            security: Access::EVENT_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
            headers: Strict::NO_OFFLINE_CACHE,
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: VolunteerOrganizationProvider::class,
    processor: VolunteerSheetProcessor::class,
    strictQueryParameterValidation: true,
)]
final readonly class VolunteerForManager
{
    /**
     * @param list<TimeRange>               $availabilities
     * @param list<VolunteerWishView>       $wishes
     * @param list<VolunteerAssignmentView> $assignments
     */
    public function __construct(
        public Uuid $id,
        public Uuid $eventId,
        public string $name,
        public array $availabilities,
        public bool $anywhere,
        public VolunteerStatus $status,
        public VolunteerOrigin $origin,
        /** La personne a demandé la suppression de sa fiche (BENO-08). */
        public bool $deletionRequested,
        public array $wishes,
        public array $assignments,
        public float $plannedHours,
        public float $doneHours,
        public \DateTimeImmutable $createdAt,
        public int $version,
        public ?Uuid $userId = null,
        public ?string $email = null,
        public ?string $phone = null,
        public ?string $skills = null,
        public ?string $message = null,
        public ?string $availabilityComment = null,
        public ?string $internalNotes = null,
    ) {
    }
}
