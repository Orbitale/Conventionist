<?php

declare(strict_types=1);

namespace App\ApiResource\Volunteer;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\Entity\Enum\AssignmentStatus;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\Volunteer\MyVolunteeringProcessor;
use App\State\Volunteer\VolunteerSpaceProvider;
use Symfony\Component\Uid\Uuid;

/**
 * Affectation vue par le bénévole, avec les consignes du poste (visibles parce qu'il y est
 * affecté).
 */
#[ApiResource(
    operations: [
        new Post(
            uriTemplate: '/me/shift-assignments/{id}/resign',
            uriVariables: ['id'],
            status: 200,
            input: false,
            openapi: new Operation(operationId: 'resignMyShiftAssignment', tags: ['Volunteer'], summary: 'Me désister d\'une affectation non pointée', description: 'Exigences : BEN-08, NOTIF-06. Conflits (409) : invalid_state.'),
            security: Access::SHIFT_ASSIGNMENT_OWN,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: VolunteerSpaceProvider::class,
    processor: MyVolunteeringProcessor::class,
    strictQueryParameterValidation: true,
)]
final readonly class MyAssignment
{
    public function __construct(
        public Uuid $id,
        public Uuid $shiftId,
        public string $postName,
        public \DateTimeImmutable $startsAt,
        public \DateTimeImmutable $endsAt,
        public AssignmentStatus $status,
        public ?string $instructions = null,
        public ?Uuid $locationId = null,
        public ?string $locationFullName = null,
        public ?\DateTimeImmutable $arrivedAt = null,
        public ?\DateTimeImmutable $leftAt = null,
    ) {
    }
}
