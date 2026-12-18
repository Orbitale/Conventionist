<?php

declare(strict_types=1);

namespace App\ApiResource\Proposal;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\ApiResource\Common\ReasonInput;
use App\Entity\Enum\RequestStatus;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\Proposal\CancellationRequestProcessor;
use App\State\Proposal\ProposalProvider;
use Symfony\Component\Uid\Uuid;

/**
 * Demande d'annulation vue par l'animateur.
 */
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/sessions/{id}/cancellation-requests',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'listMySessionCancellationRequests', tags: ['Proposal'], summary: 'Demandes d\'annulation de ma séance', description: 'Exigences : PROP-13.'),
            security: Access::SESSION_HOST,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/sessions/{id}/cancellation-requests',
            uriVariables: ['id'],
            input: ReasonInput::class,
            openapi: new Operation(operationId: 'requestSessionCancellation', tags: ['Proposal'], summary: 'Demander l\'annulation de ma séance', description: 'Exigences : PROP-13, PROP-06, NOTIF-06. Conflits (409) : request_exists, session_started.'),
            security: Access::SESSION_HOST,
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
final readonly class MySessionCancellationRequest
{
    public function __construct(
        public Uuid $id,
        public Uuid $sessionId,
        public RequestStatus $status,
        public \DateTimeImmutable $createdAt,
        public ?string $reason = null,
        public ?string $decisionMessage = null,
        public ?\DateTimeImmutable $decidedAt = null,
    ) {
    }
}
