<?php

declare(strict_types=1);

namespace App\ApiResource\Volunteer;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\Entity\Enum\AssignmentStatus;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\Volunteer\ShiftAssignmentProcessor;
use App\State\Volunteer\VolunteerOrganizationProvider;
use Symfony\Component\Uid\Uuid;

/**
 * Bénévole affecté à un créneau lié à la séance, vu par l'animateur : nom et pointage
 * seulement.
 */
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/sessions/{id}/volunteers',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'listSessionVolunteers', tags: ['Volunteer'], summary: 'Bénévoles de ma séance (nom seulement)', description: 'Exigences : PROP-11, PROP-09.'),
            paginationEnabled: false,
            security: Access::SESSION_HOST,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/shift-assignments/{id}/host-check-in',
            uriVariables: ['id'],
            status: 200,
            input: false,
            openapi: new Operation(operationId: 'hostCheckInShiftAssignment', tags: ['Volunteer'], summary: 'Pointer l\'arrivée d\'un bénévole de ma séance (« déclaré par l\'animateur »)', description: 'Exigences : PROP-11. Conflits (409) : invalid_state, outside_check_window.'),
            security: Access::SHIFT_ASSIGNMENT_HOST_CHECK,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/shift-assignments/{id}/host-check-out',
            uriVariables: ['id'],
            status: 200,
            input: false,
            openapi: new Operation(operationId: 'hostCheckOutShiftAssignment', tags: ['Volunteer'], summary: 'Pointer le départ d\'un bénévole de ma séance', description: 'Exigences : PROP-11. Conflits (409) : invalid_state, outside_check_window.'),
            security: Access::SHIFT_ASSIGNMENT_HOST_CHECK,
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
final readonly class SessionVolunteerForHost
{
    public function __construct(
        public Uuid $id,
        public string $name,
        public string $postName,
        public \DateTimeImmutable $startsAt,
        public \DateTimeImmutable $endsAt,
        public AssignmentStatus $status,
        public ?\DateTimeImmutable $arrivedAt = null,
        public ?\DateTimeImmutable $leftAt = null,
    ) {
    }
}
