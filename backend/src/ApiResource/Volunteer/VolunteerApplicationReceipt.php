<?php

declare(strict_types=1);

namespace App\ApiResource\Volunteer;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\Security\Http\Strict;
use App\State\Volunteer\VolunteerApplicationProcessor;
use App\State\Volunteer\VolunteerSpaceProvider;
use Symfony\Component\Uid\Uuid;

/**
 * Réponse à une candidature ; sans session, identique qu'une candidature ou un compte existe
 * ou non (BEN-03).
 */
#[ApiResource(
    operations: [
        new Post(
            uriTemplate: '/public/events/{slug}/volunteers',
            uriVariables: ['slug'],
            input: ApplyAsVolunteerInput::class,
            openapi: new Operation(operationId: 'applyAsVolunteer', tags: ['Volunteer'], summary: 'Candidater comme bénévole (avec ou sans compte)', description: 'Exigences : BEN-01, BEN-02, BEN-03, CPT-08, SEC-09, SEC-25, NOTIF-02, NOTIF-06. Conflits (409) : applications_closed, already_applied, wish_limit.'),
            security: Access::PUBLIC,
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: VolunteerSpaceProvider::class,
    processor: VolunteerApplicationProcessor::class,
    strictQueryParameterValidation: true,
)]
final readonly class VolunteerApplicationReceipt
{
    public function __construct(
        /** `submitted` (compte connecté) ou `confirmation_sent`. */
        public string $outcome,
        /** Seulement pour un compte connecté. */
        public ?Uuid $volunteerId = null,
        public ?string $demoLink = null,
    ) {
    }
}
