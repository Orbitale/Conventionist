<?php

declare(strict_types=1);

namespace App\ApiResource\Proposal;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\NotImplemented\NotImplementedProcessor;
use App\State\Proposal\ProposalProvider;
use Symfony\Component\Uid\Uuid;

/**
 * Créneau vide « proposable », suggérable par un animateur.
 */
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/events/{id}/proposable-slots',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'listProposableSlots', tags: ['Proposal'], summary: 'Créneaux proposables d\'un évènement', description: 'Exigences : PROP-04, PROG-02.'),
            paginationEnabled: false,
            security: Access::EVENT_PROPOSE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new GetCollection(
            uriTemplate: '/public/events/{slug}/proposable-slots',
            uriVariables: ['slug'],
            openapi: new Operation(operationId: 'listPublicProposableSlots', tags: ['Proposal'], summary: 'Créneaux proposables, sans compte (programme publié et propositions ouvertes)', description: 'Exigences : PROP-04, EVT-14, SEC-25.'),
            paginationEnabled: false,
            security: Access::PUBLIC,
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: ProposalProvider::class,
    processor: NotImplementedProcessor::class,
    strictQueryParameterValidation: true,
)]
final readonly class ProposableSlot
{
    public function __construct(
        public Uuid $id,
        public \DateTimeImmutable $startsAt,
        public \DateTimeImmutable $endsAt,
        public Uuid $locationId,
        public string $locationFullName,
        public ?string $equipment = null,
    ) {
    }
}
