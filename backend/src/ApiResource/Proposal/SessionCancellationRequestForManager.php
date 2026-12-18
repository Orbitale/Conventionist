<?php

declare(strict_types=1);

namespace App\ApiResource\Proposal;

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
use App\State\Proposal\CancellationRequestProcessor;
use App\State\Proposal\ProposalProvider;
use Symfony\Component\Uid\Uuid;

#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/events/{id}/session-cancellation-requests',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'listSessionCancellationRequests', tags: ['Proposal'], summary: 'Demandes d\'annulation de séance d\'un évènement', description: 'Exigences : PROP-13, EVT-03.'),
            security: Access::EVENT_READ,
            extraProperties: Deny::AS_NOT_FOUND,
            parameters: ['status' => new QueryParameter(schema: ['type' => 'string', 'enum' => ['open', 'accepted', 'declined']])],
        ),
        new Post(
            uriTemplate: '/session-cancellation-requests/{id}/accept',
            uriVariables: ['id'],
            status: 200,
            input: AcceptSessionCancellationInput::class,
            openapi: new Operation(operationId: 'acceptSessionCancellation', tags: ['Proposal'], summary: 'Accepter une demande d\'annulation (annule la séance)', description: 'Exigences : PROP-13, PROG-09, NOTIF-09. Conflits (409) : invalid_state, session_started.'),
            security: Access::CANCELLATION_REQUEST_DECIDE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/session-cancellation-requests/{id}/decline',
            uriVariables: ['id'],
            status: 200,
            input: MessageInput::class,
            openapi: new Operation(operationId: 'declineSessionCancellation', tags: ['Proposal'], summary: 'Refuser une demande d\'annulation', description: 'Exigences : PROP-13, NOTIF-09. Conflits (409) : invalid_state.'),
            security: Access::CANCELLATION_REQUEST_DECIDE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: ProposalProvider::class,
    processor: CancellationRequestProcessor::class,
    strictQueryParameterValidation: true,
)]
final readonly class SessionCancellationRequestForManager
{
    public function __construct(
        public Uuid $id,
        public Uuid $sessionId,
        public string $sessionTitle,
        public \DateTimeImmutable $startsAt,
        public \DateTimeImmutable $endsAt,
        public string $requestedByName,
        public RequestStatus $status,
        public \DateTimeImmutable $createdAt,
        public ?string $reason = null,
    ) {
    }
}
