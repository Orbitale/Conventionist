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
use App\Entity\Enum\RequestStatus;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\Volunteer\VolunteerOrganizationProvider;
use App\State\Volunteer\VolunteerRequestProcessor;
use Symfony\Component\Uid\Uuid;

/**
 * Demande de bénévoles d'un animateur (BENO-11).
 */
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/events/{id}/volunteer-requests',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'listVolunteerRequests', tags: ['Volunteer'], summary: 'Demandes de bénévoles des animateurs', description: 'Exigences : BENO-11, EVT-03.'),
            security: Access::EVENT_READ,
            extraProperties: Deny::AS_NOT_FOUND,
            parameters: ['status' => new QueryParameter(schema: ['type' => 'string', 'enum' => ['open', 'accepted', 'declined']])],
        ),
        new Post(
            uriTemplate: '/volunteer-requests/{id}/fulfil',
            uriVariables: ['id'],
            status: 200,
            input: FulfilVolunteerRequestInput::class,
            openapi: new Operation(operationId: 'fulfilVolunteerRequest', tags: ['Volunteer'], summary: 'Transformer une demande en créneau bénévole', description: 'Exigences : BENO-11, NOTIF-09. Conflits (409) : invalid_state.'),
            security: Access::VOLUNTEER_REQUEST_DECIDE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/volunteer-requests/{id}/decline',
            uriVariables: ['id'],
            status: 200,
            input: MessageInput::class,
            openapi: new Operation(operationId: 'declineVolunteerRequest', tags: ['Volunteer'], summary: 'Décliner une demande de bénévoles', description: 'Exigences : BENO-11, NOTIF-09. Conflits (409) : invalid_state.'),
            security: Access::VOLUNTEER_REQUEST_DECIDE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: VolunteerOrganizationProvider::class,
    processor: VolunteerRequestProcessor::class,
    strictQueryParameterValidation: true,
)]
final readonly class VolunteerRequestForManager
{
    public function __construct(
        public Uuid $id,
        public Uuid $sessionId,
        public string $sessionTitle,
        public \DateTimeImmutable $startsAt,
        public \DateTimeImmutable $endsAt,
        public int $count,
        public string $requestedByName,
        public RequestStatus $status,
        public \DateTimeImmutable $createdAt,
        public ?string $instructions = null,
        public ?Uuid $shiftId = null,
    ) {
    }
}
