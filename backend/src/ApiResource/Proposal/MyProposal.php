<?php

declare(strict_types=1);

namespace App\ApiResource\Proposal;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\ApiResource\Common\VersionInput;
use App\Entity\Enum\ProposalStatus;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\Proposal\ProposalProcessor;
use App\State\Proposal\ProposalProvider;
use Symfony\Component\Uid\Uuid;

/**
 * Proposition vue par les animateurs de l'activité.
 */
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/me/proposals',
            openapi: new Operation(operationId: 'listMyProposals', tags: ['Proposal'], summary: 'Mes propositions', description: 'Exigences : PROP-01, PROP-05, CPT-07.'),
            security: Access::USER,
            parameters: ['eventId' => new QueryParameter(schema: ['type' => 'string', 'format' => 'uuid'])],
        ),
        new Get(
            uriTemplate: '/me/proposals/{id}',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'getMyProposal', tags: ['Proposal'], summary: 'Lire une de mes propositions', description: 'Exigences : PROP-05.'),
            security: Access::PROPOSAL_OWN,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/events/{id}/proposals',
            uriVariables: ['id'],
            input: SubmitProposalInput::class,
            openapi: new Operation(operationId: 'submitProposal', tags: ['Proposal'], summary: 'Proposer une activité à un évènement publié', description: 'Exigences : PROP-04, PROP-08, SEC-25, NOTIF-06. Conflits (409) : proposals_closed, proposal_exists, proposal_limit, activity_limit.'),
            security: Access::EVENT_PROPOSE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Put(
            uriTemplate: '/me/proposals/{id}',
            uriVariables: ['id'],
            input: UpdateProposalInput::class,
            openapi: new Operation(operationId: 'updateMyProposal', tags: ['Proposal'], summary: 'Modifier une proposition envoyée', description: 'Exigences : PROP-06. Conflits (409) : invalid_state, stale_object.'),
            security: Access::PROPOSAL_OWN,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/me/proposals/{id}/withdraw',
            uriVariables: ['id'],
            status: 200,
            input: VersionInput::class,
            openapi: new Operation(operationId: 'withdrawMyProposal', tags: ['Proposal'], summary: 'Retirer une proposition envoyée ou retenue', description: 'Exigences : PROP-06, NOTIF-06. Conflits (409) : invalid_state, stale_object.'),
            security: Access::PROPOSAL_OWN,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: ProposalProvider::class,
    processor: ProposalProcessor::class,
    strictQueryParameterValidation: true,
)]
final readonly class MyProposal
{
    /**
     * @param list<ProposalSuggestionView> $suggestions
     * @param list<ProposalSessionRef>     $sessions
     */
    public function __construct(
        public Uuid $id,
        public Uuid $activityId,
        public string $activityName,
        public Uuid $eventId,
        public string $eventName,
        public string $eventSlug,
        public bool $eventAvailable,
        public string $timezone,
        public ProposalStatus $status,
        public int $desiredSessionCount,
        public array $suggestions,
        public array $sessions,
        public \DateTimeImmutable $createdAt,
        public int $version,
        public ?string $message = null,
        public ?string $organizerMessage = null,
    ) {
    }
}
