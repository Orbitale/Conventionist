<?php

declare(strict_types=1);

namespace App\ApiResource\Volunteer;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\ApiResource\Common\TimeRange;
use App\ApiResource\Common\VersionInput;
use App\Entity\Enum\VolunteerStatus;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\Volunteer\MyVolunteeringProcessor;
use App\State\Volunteer\VolunteerSpaceProvider;
use Symfony\Component\Uid\Uuid;

/**
 * « Mon bénévolat » : candidature, souhaits, affectations (BEN-04). Jamais les notes internes.
 */
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/me/volunteering',
            openapi: new Operation(operationId: 'listMyVolunteering', tags: ['Volunteer'], summary: 'Mes candidatures bénévoles', description: 'Exigences : BEN-04, CPT-07, EVT-11, HL-05.'),
            security: Access::USER,
        ),
        new Get(
            uriTemplate: '/me/volunteering/{id}',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'getMyVolunteering', tags: ['Volunteer'], summary: 'Mon bénévolat à un évènement', description: 'Exigences : BEN-04.'),
            security: Access::VOLUNTEER_OWN,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Put(
            uriTemplate: '/me/volunteering/{id}',
            uriVariables: ['id'],
            input: UpdateMyVolunteeringInput::class,
            openapi: new Operation(operationId: 'updateMyVolunteering', tags: ['Volunteer'], summary: 'Modifier mes coordonnées, compétences et disponibilités', description: 'Exigences : BEN-05, BADGE-02. Conflits (409) : stale_object.'),
            security: Access::VOLUNTEER_OWN,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/me/volunteering/{id}/wishes',
            uriVariables: ['id'],
            status: 200,
            input: ShiftWishInput::class,
            openapi: new Operation(operationId: 'addMyShiftWish', tags: ['Volunteer'], summary: 'Ajouter un souhait (créneau existant ou plage proposée)', description: 'Exigences : BEN-05, BEN-07, BEN-09. Conflits (409) : wish_limit.'),
            security: Access::VOLUNTEER_OWN,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/me/shift-wishes/{id}/withdraw',
            uriVariables: ['id'],
            status: 200,
            input: false,
            openapi: new Operation(operationId: 'withdrawMyShiftWish', tags: ['Volunteer'], summary: 'Retirer un souhait non traité', description: 'Exigences : BEN-05. Conflits (409) : invalid_state.'),
            security: Access::SHIFT_WISH_OWN,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/me/volunteering/{id}/self-assign',
            uriVariables: ['id'],
            status: 200,
            input: SelfAssignInput::class,
            openapi: new Operation(operationId: 'selfAssignToShift', tags: ['Volunteer'], summary: 'M\'inscrire sur un créneau en libre-service', description: 'Exigences : BEN-06, SEC-14. Conflits (409) : volunteer_not_accepted, assignment_overlap, shift_full, outside_availability.'),
            security: Access::VOLUNTEER_OWN,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/me/volunteering/{id}/withdraw',
            uriVariables: ['id'],
            status: 200,
            input: VersionInput::class,
            openapi: new Operation(operationId: 'withdrawMyVolunteering', tags: ['Volunteer'], summary: 'Retirer ma candidature', description: 'Exigences : BEN-08, NOTIF-06. Conflits (409) : invalid_state, stale_object.'),
            security: Access::VOLUNTEER_OWN,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: VolunteerSpaceProvider::class,
    processor: MyVolunteeringProcessor::class,
    strictQueryParameterValidation: true,
)]
final readonly class MyVolunteering
{
    /**
     * @param list<TimeRange>         $availabilities
     * @param list<VolunteerWishView> $wishes
     * @param list<MyAssignment>      $assignments
     */
    public function __construct(
        public Uuid $id,
        public Uuid $eventId,
        public string $eventName,
        public string $eventSlug,
        public bool $eventAvailable,
        public string $timezone,
        public VolunteerStatus $status,
        public string $name,
        public array $availabilities,
        public bool $anywhere,
        public array $wishes,
        #[ApiProperty(readableLink: true)]
        public array $assignments,
        public float $plannedHours,
        public float $doneHours,
        public int $version,
        /** Sa propre adresse (annexe B, « soi »). */
        public ?string $ownEmail = null,
        public ?string $ownPhone = null,
        public ?string $skills = null,
        public ?string $message = null,
        public ?string $availabilityComment = null,
        /** Message de l'organisation sur la dernière décision, écrit pour la personne. */
        public ?string $decisionMessage = null,
    ) {
    }
}
