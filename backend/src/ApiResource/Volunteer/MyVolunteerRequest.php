<?php

declare(strict_types=1);

namespace App\ApiResource\Volunteer;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\Entity\Enum\RequestStatus;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\Volunteer\VolunteerOrganizationProvider;
use App\State\Volunteer\VolunteerRequestProcessor;
use Symfony\Component\Uid\Uuid;

/**
 * Demande de bénévoles vue par l'animateur.
 */
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/sessions/{id}/volunteer-requests',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'listMyVolunteerRequests', tags: ['Volunteer'], summary: 'Demandes de bénévoles de ma séance', description: 'Exigences : PROP-11.'),
            security: Access::SESSION_HOST,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/sessions/{id}/volunteer-requests',
            uriVariables: ['id'],
            input: RequestVolunteersInput::class,
            openapi: new Operation(operationId: 'requestVolunteers', tags: ['Volunteer'], summary: 'Demander des bénévoles pour ma séance', description: 'Exigences : PROP-11, NOTIF-06. Conflits (409) : request_limit.'),
            security: Access::SESSION_HOST,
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
final readonly class MyVolunteerRequest
{
    public function __construct(
        public Uuid $id,
        public Uuid $sessionId,
        public int $count,
        public RequestStatus $status,
        public \DateTimeImmutable $createdAt,
        public ?string $instructions = null,
        public ?string $decisionMessage = null,
    ) {
    }
}
