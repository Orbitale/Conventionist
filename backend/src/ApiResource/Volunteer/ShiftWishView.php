<?php

declare(strict_types=1);

namespace App\ApiResource\Volunteer;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\ApiResource\Common\MessageInput;
use App\Entity\Enum\WishStatus;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\Volunteer\ShiftWishProcessor;
use App\State\Volunteer\VolunteerOrganizationProvider;
use Symfony\Component\Uid\Uuid;

/**
 * Souhait à traiter (GE ; RE pour les postes de son équipe).
 */
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/events/{id}/shift-wishes',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'listShiftWishes', tags: ['Volunteer'], summary: 'Souhaits des bénévoles', description: 'Exigences : BENO-06.'),
            security: Access::EVENT_VOLUNTEERS_READ,
            extraProperties: Deny::AS_NOT_FOUND,
            parameters: ['status' => new QueryParameter(schema: ['type' => 'string', 'enum' => ['pending', 'accepted', 'declined', 'withdrawn']]), 'postId' => new QueryParameter(schema: ['type' => 'string', 'format' => 'uuid']), 'volunteerId' => new QueryParameter(schema: ['type' => 'string', 'format' => 'uuid'])],
        ),
        new Post(
            uriTemplate: '/shift-wishes/{id}/accept',
            uriVariables: ['id'],
            status: 200,
            output: ShiftAssignmentView::class,
            input: AcceptShiftWishInput::class,
            openapi: new Operation(operationId: 'acceptShiftWish', tags: ['Volunteer'], summary: 'Accepter un souhait : affecter, créer ou ajuster un créneau', description: 'Exigences : BENO-06, BENO-07, BEN-09, SEC-14, NOTIF-05. Conflits (409) : volunteer_not_accepted, assignment_overlap, shift_full, outside_availability, invalid_state.'),
            security: Access::SHIFT_WISH_DECIDE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/shift-wishes/{id}/decline',
            uriVariables: ['id'],
            status: 200,
            input: MessageInput::class,
            openapi: new Operation(operationId: 'declineShiftWish', tags: ['Volunteer'], summary: 'Décliner un souhait', description: 'Exigences : BENO-06, NOTIF-05. Conflits (409) : invalid_state.'),
            security: Access::SHIFT_WISH_DECIDE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: VolunteerOrganizationProvider::class,
    processor: ShiftWishProcessor::class,
    strictQueryParameterValidation: true,
)]
final readonly class ShiftWishView
{
    public function __construct(
        public Uuid $id,
        public Uuid $volunteerId,
        public string $volunteerName,
        public Uuid $postId,
        public string $postName,
        public \DateTimeImmutable $startsAt,
        public \DateTimeImmutable $endsAt,
        public WishStatus $status,
        public \DateTimeImmutable $createdAt,
        public ?Uuid $shiftId = null,
        public ?string $comment = null,
    ) {
    }
}
