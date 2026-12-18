<?php

declare(strict_types=1);

namespace App\ApiResource\Volunteer;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\ApiResource\Common\VersionInput;
use App\Entity\Enum\AssignmentOrigin;
use App\Entity\Enum\AssignmentStatus;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\Volunteer\ShiftAssignmentProcessor;
use App\State\Volunteer\VolunteerOrganizationProvider;
use Symfony\Component\Uid\Uuid;

/**
 * Affectation (GE ; RE pour son équipe) : nom du bénévole, jamais ses coordonnées.
 */
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/events/{id}/shift-assignments',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'listShiftAssignments', tags: ['Volunteer'], summary: 'Affectations (planning, jour J ; `current=true` : créneaux en cours et à venir)', description: 'Exigences : BENO-02, BENO-10, BENO-12, HL-05.'),
            security: Access::EVENT_VOLUNTEERS_READ,
            extraProperties: Deny::AS_NOT_FOUND,
            parameters: ['day' => new QueryParameter(schema: ['type' => 'string', 'format' => 'date']), 'teamId' => new QueryParameter(schema: ['type' => 'string', 'format' => 'uuid']), 'postId' => new QueryParameter(schema: ['type' => 'string', 'format' => 'uuid']), 'shiftId' => new QueryParameter(schema: ['type' => 'string', 'format' => 'uuid']), 'volunteerId' => new QueryParameter(schema: ['type' => 'string', 'format' => 'uuid']), 'current' => new QueryParameter(schema: ['type' => 'boolean'])],
        ),
        new Post(
            uriTemplate: '/volunteer-shifts/{id}/assignments',
            uriVariables: ['id'],
            input: AssignVolunteerInput::class,
            openapi: new Operation(operationId: 'assignVolunteer', tags: ['Volunteer'], summary: 'Affecter un bénévole à un créneau', description: 'Exigences : BENO-07, SEC-14, NOTIF-05. Conflits (409) : volunteer_not_accepted, assignment_overlap, shift_full, outside_availability.'),
            security: Access::VOLUNTEER_SHIFT_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/shift-assignments/{id}/remove',
            uriVariables: ['id'],
            status: 200,
            input: VersionInput::class,
            openapi: new Operation(operationId: 'removeShiftAssignment', tags: ['Volunteer'], summary: 'Retirer une affectation', description: 'Exigences : BENO-07, BENO-R5, NOTIF-05. Conflits (409) : invalid_state, stale_object.'),
            security: Access::SHIFT_ASSIGNMENT_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/shift-assignments/{id}/check-in',
            uriVariables: ['id'],
            status: 200,
            input: ShiftCheckInput::class,
            openapi: new Operation(operationId: 'checkInShiftAssignment', tags: ['Volunteer'], summary: 'Pointer l\'arrivée d\'un bénévole', description: 'Exigences : BENO-10. Conflits (409) : invalid_state.'),
            security: Access::SHIFT_ASSIGNMENT_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/shift-assignments/{id}/check-out',
            uriVariables: ['id'],
            status: 200,
            input: ShiftCheckInput::class,
            openapi: new Operation(operationId: 'checkOutShiftAssignment', tags: ['Volunteer'], summary: 'Pointer le départ d\'un bénévole', description: 'Exigences : BENO-10. Conflits (409) : invalid_state.'),
            security: Access::SHIFT_ASSIGNMENT_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/shift-assignments/{id}/mark-absent',
            uriVariables: ['id'],
            status: 200,
            input: false,
            openapi: new Operation(operationId: 'markShiftAssignmentAbsent', tags: ['Volunteer'], summary: 'Marquer un bénévole absent', description: 'Exigences : BENO-10. Conflits (409) : invalid_state.'),
            security: Access::SHIFT_ASSIGNMENT_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/shift-assignments/{id}/reset-attendance',
            uriVariables: ['id'],
            status: 200,
            input: false,
            openapi: new Operation(operationId: 'resetShiftAssignmentAttendance', tags: ['Volunteer'], summary: 'Corriger un pointage (retour à « affectée »)', description: 'Exigences : BENO-10, PROP-11. Conflits (409) : invalid_state.'),
            security: Access::SHIFT_ASSIGNMENT_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: VolunteerOrganizationProvider::class,
    processor: ShiftAssignmentProcessor::class,
    strictQueryParameterValidation: true,
)]
final readonly class ShiftAssignmentView
{
    public function __construct(
        public Uuid $id,
        public Uuid $shiftId,
        public Uuid $postId,
        public string $postName,
        public Uuid $volunteerId,
        public string $volunteerName,
        public \DateTimeImmutable $startsAt,
        public \DateTimeImmutable $endsAt,
        public AssignmentStatus $status,
        public AssignmentOrigin $origin,
        /** Pointage « déclaré par l'animateur ». */
        public bool $hostDeclared,
        public int $version,
        public ?Uuid $teamId = null,
        public ?\DateTimeImmutable $arrivedAt = null,
        public ?\DateTimeImmutable $leftAt = null,
    ) {
    }
}
