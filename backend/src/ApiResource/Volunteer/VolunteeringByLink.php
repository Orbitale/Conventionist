<?php

declare(strict_types=1);

namespace App\ApiResource\Volunteer;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\ApiResource\Common\Acknowledgement;
use App\ApiResource\Common\TimeRange;
use App\ApiResource\Common\TokenInput;
use App\Entity\Enum\SignedLinkPurpose;
use App\Entity\Enum\VolunteerOrigin;
use App\Entity\Enum\VolunteerStatus;
use App\Security\Http\Strict;
use App\State\Volunteer\MyVolunteeringProcessor;
use App\State\Volunteer\VolunteerLinkProcessor;
use App\State\Volunteer\VolunteerSpaceProvider;

/**
 * « Mon bénévolat » lu par le lien signé d'une candidature sans compte (SEC-17) : uniquement
 * cette candidature.
 */
#[ApiResource(
    operations: [
        new Post(
            uriTemplate: '/public/volunteer-links/view',
            status: 200,
            input: TokenInput::class,
            openapi: new Operation(operationId: 'viewVolunteeringByLink', tags: ['Volunteer'], summary: 'Lire ma candidature par son lien signé', description: 'Exigences : BEN-02, BEN-04, SEC-13, SEC-17.'),
            security: Access::PUBLIC,
        ),
        new Post(
            uriTemplate: '/public/volunteer-links/confirm',
            read: true,
            status: 200,
            input: TokenInput::class,
            openapi: new Operation(operationId: 'confirmVolunteeringByLink', tags: ['Volunteer'], summary: 'Confirmer une candidature faite sans compte', description: 'Exigences : BEN-02, CPT-08, NOTIF-06.'),
            security: Access::PUBLIC,
        ),
        new Post(
            uriTemplate: '/public/volunteer-links/update',
            status: 200,
            input: UpdateVolunteerByLinkInput::class,
            openapi: new Operation(operationId: 'updateVolunteeringByLink', tags: ['Volunteer'], summary: 'Modifier ma candidature par son lien de gestion', description: 'Exigences : BEN-02, BEN-05.'),
            security: Access::PUBLIC,
        ),
        new Post(
            uriTemplate: '/public/volunteer-links/add-wish',
            status: 200,
            input: AddWishByLinkInput::class,
            openapi: new Operation(operationId: 'addShiftWishByLink', tags: ['Volunteer'], summary: 'Ajouter un souhait par le lien de gestion', description: 'Exigences : BEN-02, BEN-05, BEN-07. Conflits (409) : wish_limit.'),
            security: Access::PUBLIC,
        ),
        new Post(
            uriTemplate: '/public/volunteer-links/withdraw-wish',
            read: true,
            status: 200,
            input: VolunteerLinkTargetInput::class,
            openapi: new Operation(operationId: 'withdrawShiftWishByLink', tags: ['Volunteer'], summary: 'Retirer un souhait non traité par le lien de gestion', description: 'Exigences : BEN-02, BEN-05. Conflits (409) : invalid_state.'),
            security: Access::PUBLIC,
        ),
        new Post(
            uriTemplate: '/public/volunteer-links/resign',
            read: true,
            status: 200,
            input: VolunteerLinkTargetInput::class,
            openapi: new Operation(operationId: 'resignShiftAssignmentByLink', tags: ['Volunteer'], summary: 'Me désister d\'une affectation par le lien de gestion', description: 'Exigences : BEN-02, BEN-08. Conflits (409) : invalid_state.'),
            security: Access::PUBLIC,
        ),
        new Post(
            uriTemplate: '/public/volunteer-links/withdraw',
            status: 200,
            input: TokenInput::class,
            openapi: new Operation(operationId: 'withdrawVolunteeringByLink', tags: ['Volunteer'], summary: 'Retirer ma candidature par le lien de gestion', description: 'Exigences : BEN-02, BEN-08. Conflits (409) : invalid_state.'),
            security: Access::PUBLIC,
        ),
        new Post(
            uriTemplate: '/public/volunteer-links/request-deletion',
            status: 202,
            output: Acknowledgement::class,
            input: TokenInput::class,
            openapi: new Operation(operationId: 'requestVolunteerDeletionByLink', tags: ['Volunteer'], summary: 'Demander la suppression d\'une fiche créée à la main', description: 'Exigences : BENO-08.'),
            security: Access::PUBLIC,
        ),
        new Post(
            uriTemplate: '/volunteer-links/attach',
            read: true,
            processor: MyVolunteeringProcessor::class,
            status: 200,
            output: MyVolunteering::class,
            input: TokenInput::class,
            openapi: new Operation(operationId: 'attachVolunteeringByLink', tags: ['Volunteer'], summary: 'Rattacher à mon compte une fiche créée à la main (lien reçu par e-mail)', description: 'Exigences : BENO-08, SEC-22, CPT-08. Conflits (409) : already_applied.'),
            security: Access::USER,
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: VolunteerSpaceProvider::class,
    processor: VolunteerLinkProcessor::class,
    strictQueryParameterValidation: true,
)]
final readonly class VolunteeringByLink
{
    /**
     * @param list<TimeRange>         $availabilities
     * @param list<VolunteerWishView> $wishes
     * @param list<MyAssignment>      $assignments
     */
    public function __construct(
        public SignedLinkPurpose $purpose,
        public string $eventName,
        public string $eventSlug,
        public string $timezone,
        public VolunteerStatus $status,
        /** `manager` : fiche créée à la main, que la personne peut rattacher ou faire supprimer (BENO-08). */
        public VolunteerOrigin $origin,
        public string $name,
        public array $availabilities,
        public bool $anywhere,
        public array $wishes,
        #[ApiProperty(readableLink: true)]
        public array $assignments,
        public float $plannedHours,
        public float $doneHours,
        public ?string $ownEmail = null,
        public ?string $ownPhone = null,
        public ?string $skills = null,
        public ?string $message = null,
        public ?string $availabilityComment = null,
        /** Message de l'organisation sur la dernière décision, écrit pour la personne. */
        public ?string $decisionMessage = null,
        public ?\DateTimeImmutable $confirmBefore = null,
    ) {
    }
}
