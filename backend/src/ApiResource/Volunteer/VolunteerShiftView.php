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
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\Volunteer\VolunteerOrganizationProvider;
use App\State\Volunteer\VolunteerShiftProcessor;
use Symfony\Component\Uid\Uuid;

/**
 * Créneau bénévole avec sa couverture (BENO-04).
 */
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/events/{id}/volunteer-shifts',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'listVolunteerShifts', tags: ['Volunteer'], summary: 'Créneaux bénévoles (planning)', description: 'Exigences : BENO-02, BENO-10, HL-05.'),
            security: Access::EVENT_VOLUNTEERS_READ,
            extraProperties: Deny::AS_NOT_FOUND,
            parameters: ['day' => new QueryParameter(schema: ['type' => 'string', 'format' => 'date']), 'teamId' => new QueryParameter(schema: ['type' => 'string', 'format' => 'uuid']), 'postId' => new QueryParameter(schema: ['type' => 'string', 'format' => 'uuid']), 'sessionId' => new QueryParameter(schema: ['type' => 'string', 'format' => 'uuid'])],
        ),
        new Get(
            uriTemplate: '/volunteer-shifts/{id}',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'getVolunteerShift', tags: ['Volunteer'], summary: 'Lire un créneau bénévole', description: 'Exigences : BENO-02, BENO-07.'),
            security: Access::VOLUNTEER_SHIFT_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/volunteer-posts/{id}/shifts',
            uriVariables: ['id'],
            input: VolunteerShiftInput::class,
            openapi: new Operation(operationId: 'createVolunteerShift', tags: ['Volunteer'], summary: 'Créer un créneau bénévole', description: 'Exigences : BENO-02, BENO-R2, BENO-R3.'),
            security: Access::VOLUNTEER_POST_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/volunteer-posts/{id}/shifts/from-session',
            uriVariables: ['id'],
            status: 201,
            input: VolunteerShiftFromSessionInput::class,
            openapi: new Operation(operationId: 'createVolunteerShiftFromSession', tags: ['Volunteer'], summary: 'Créer un créneau bénévole lié à une séance, avec marges', description: 'Exigences : BENO-03, SEC-07.'),
            security: Access::VOLUNTEER_POST_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Put(
            uriTemplate: '/volunteer-shifts/{id}',
            uriVariables: ['id'],
            input: UpdateVolunteerShiftInput::class,
            openapi: new Operation(operationId: 'updateVolunteerShift', tags: ['Volunteer'], summary: 'Modifier ou déplacer un créneau bénévole', description: 'Exigences : BENO-02, BENO-06, NOTIF-05. Conflits (409) : assignment_overlap, capacity_below_assigned, stale_object.'),
            security: Access::VOLUNTEER_SHIFT_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/volunteer-shifts/{id}/duplicate',
            uriVariables: ['id'],
            status: 201,
            input: DuplicateVolunteerShiftInput::class,
            openapi: new Operation(operationId: 'duplicateVolunteerShift', tags: ['Volunteer'], summary: 'Dupliquer un créneau bénévole', description: 'Exigences : BENO-02.'),
            security: Access::VOLUNTEER_SHIFT_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Delete(
            uriTemplate: '/volunteer-shifts/{id}',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'deleteVolunteerShift', tags: ['Volunteer'], summary: 'Supprimer un créneau bénévole sans affectation active (ses souhaits deviennent déclinés)', description: 'Exigences : BENO-02, BENO-R5, RT-03. Conflits (409) : has_dependents.'),
            security: Access::VOLUNTEER_SHIFT_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Get(
            uriTemplate: '/events/{id}/exports/volunteer-planning',
            uriVariables: ['id'],
            outputFormats: ['csv' => ['text/csv']],
            output: false,
            openapi: new Operation(operationId: 'exportVolunteerPlanning', tags: ['Volunteer'], responses: ['200' => new Response(description: 'Fichier', content: new \ArrayObject(['text/csv' => new MediaType(schema: new \ArrayObject(['type' => 'string', 'format' => 'binary']))]))], summary: 'Export CSV du planning, par bénévole ou par poste', description: 'Exigences : BENO-12, SEC-08, SEC-12.'),
            security: Access::EVENT_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
            headers: Strict::NO_OFFLINE_CACHE,
            parameters: ['groupBy' => new QueryParameter(schema: ['type' => 'string', 'enum' => ['volunteer', 'post']], required: true)],
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: VolunteerOrganizationProvider::class,
    processor: VolunteerShiftProcessor::class,
    strictQueryParameterValidation: true,
)]
final readonly class VolunteerShiftView
{
    public function __construct(
        public Uuid $id,
        public Uuid $postId,
        public string $postName,
        public \DateTimeImmutable $startsAt,
        public \DateTimeImmutable $endsAt,
        public int $minVolunteers,
        public bool $selfService,
        /** Affectations actives. */
        public int $filled,
        /** max(0, minimum − pourvus). */
        public int $missing,
        /** `understaffed`, `sufficient`, `full`. */
        public string $coverage,
        public int $version,
        public ?Uuid $teamId = null,
        public ?int $maxVolunteers = null,
        public ?Uuid $sessionId = null,
        public ?string $sessionTitle = null,
    ) {
    }
}
