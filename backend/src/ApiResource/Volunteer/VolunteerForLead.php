<?php

declare(strict_types=1);

namespace App\ApiResource\Volunteer;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\ApiResource\Common\TimeRange;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\NotImplemented\NotImplementedProcessor;
use App\State\Volunteer\VolunteerOrganizationProvider;
use Symfony\Component\Uid\Uuid;

/**
 * Bénévole accepté vu par un responsable d'équipe : jamais de coordonnées ni de notes internes
 * (BENO-09).
 */
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/events/{id}/accepted-volunteers',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'listAcceptedVolunteers', tags: ['Volunteer'], summary: 'Bénévoles acceptés de l\'évènement (lecture restreinte du RE)', description: 'Exigences : BENO-09, BENO-07.'),
            security: Access::EVENT_VOLUNTEERS_READ,
            extraProperties: Deny::AS_NOT_FOUND,
            parameters: ['search' => new QueryParameter(schema: ['type' => 'string']), 'postId' => new QueryParameter(schema: ['type' => 'string', 'format' => 'uuid'])],
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: VolunteerOrganizationProvider::class,
    processor: NotImplementedProcessor::class,
    strictQueryParameterValidation: true,
)]
final readonly class VolunteerForLead
{
    /**
     * @param list<TimeRange>               $availabilities
     * @param list<VolunteerAssignmentView> $assignments
     * @param list<VolunteerWishView>       $wishes
     */
    public function __construct(
        public Uuid $id,
        public string $name,
        public array $availabilities,
        public array $assignments,
        /** Souhaits portant sur les postes de son équipe. */
        public array $wishes,
        /** Vrai si `getVolunteerContact` est permis au demandeur. */
        public bool $contactReadable,
        public ?string $skills = null,
        public ?string $availabilityComment = null,
    ) {
    }
}
