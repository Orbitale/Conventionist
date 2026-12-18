<?php

declare(strict_types=1);

namespace App\ApiResource\Proposal;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\ApiResource\Common\MessageVersionInput;
use App\ApiResource\Common\VersionInput;
use App\ApiResource\Schedule\SessionForManager;
use App\Entity\Enum\ActivityType;
use App\Entity\Enum\ProposalStatus;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\Proposal\ProposalProcessor;
use App\State\Proposal\ProposalProvider;
use Symfony\Component\Uid\Uuid;

/**
 * Proposition reçue, vue par les gestionnaires (besoins particuliers et matériel compris ;
 * jamais d'e-mail).
 */
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/events/{id}/proposals',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'listEventProposals', tags: ['Proposal'], summary: 'Propositions reçues par un évènement', description: 'Exigences : PROP-07.'),
            security: Access::EVENT_READ,
            extraProperties: Deny::AS_NOT_FOUND,
            parameters: ['status' => new QueryParameter(schema: ['type' => 'string', 'enum' => ['submitted', 'shortlisted', 'placed', 'declined', 'withdrawn']]), 'search' => new QueryParameter(schema: ['type' => 'string'])],
        ),
        new Get(
            uriTemplate: '/proposals/{id}',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'getProposal', tags: ['Proposal'], summary: 'Lire une proposition reçue', description: 'Exigences : PROP-07.'),
            security: Access::PROPOSAL_DECIDE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/proposals/{id}/shortlist',
            uriVariables: ['id'],
            status: 200,
            input: MessageVersionInput::class,
            openapi: new Operation(operationId: 'shortlistProposal', tags: ['Proposal'], summary: 'Retenir une proposition sans la placer', description: 'Exigences : PROP-07, NOTIF-03. Conflits (409) : invalid_state, stale_object.'),
            security: Access::PROPOSAL_DECIDE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/proposals/{id}/decline',
            uriVariables: ['id'],
            status: 200,
            input: MessageVersionInput::class,
            openapi: new Operation(operationId: 'declineProposal', tags: ['Proposal'], summary: 'Refuser une proposition', description: 'Exigences : PROP-07, NOTIF-03. Conflits (409) : invalid_state, stale_object.'),
            security: Access::PROPOSAL_DECIDE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/proposals/{id}/reopen',
            uriVariables: ['id'],
            status: 200,
            input: VersionInput::class,
            openapi: new Operation(operationId: 'reopenProposal', tags: ['Proposal'], summary: 'Remettre en attente une proposition refusée', description: 'Exigences : PROP-07. Conflits (409) : invalid_state, stale_object.'),
            security: Access::PROPOSAL_DECIDE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/proposals/{id}/place',
            uriVariables: ['id'],
            status: 201,
            output: SessionForManager::class,
            input: PlaceProposalInput::class,
            openapi: new Operation(operationId: 'placeProposal', tags: ['Proposal'], summary: 'Placer l\'activité proposée sur un créneau (crée une séance)', description: 'Exigences : PROP-07, PROG-05, PROG-R6, PROP-14, SEC-07, NOTIF-03. Conflits (409) : slot_filled, slot_overlap, invalid_state, stale_object.'),
            security: Access::PROPOSAL_DECIDE,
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
final readonly class ProposalForManager
{
    /**
     * @param list<string>                 $hosts
     * @param list<ProposalSuggestionView> $suggestions
     * @param list<ProposalSessionRef>     $sessions
     */
    public function __construct(
        public Uuid $id,
        public Uuid $eventId,
        public ProposalStatus $status,
        public int $desiredSessionCount,
        public Uuid $activityId,
        public string $activityName,
        public ActivityType $activityType,
        public array $hosts,
        public array $suggestions,
        public array $sessions,
        public \DateTimeImmutable $createdAt,
        public int $version,
        public ?string $message = null,
        public ?string $organizerMessage = null,
        public ?string $activityDescription = null,
        public ?int $usualDurationMinutes = null,
        public ?int $minParticipants = null,
        public ?int $maxParticipants = null,
        public ?string $audience = null,
        public ?string $requiredEquipment = null,
        public ?string $specialNeeds = null,
    ) {
    }
}
