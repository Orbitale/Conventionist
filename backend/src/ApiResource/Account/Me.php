<?php

declare(strict_types=1);

namespace App\ApiResource\Account;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Account\Input\NewEmailInput;
use App\ApiResource\Account\Input\NewPasswordInput;
use App\ApiResource\Account\Input\NoInput;
use App\ApiResource\Account\Input\UpdateMeInput;
use App\Security\Http\Strict;
use App\State\Account\MeProcessor;
use App\State\Account\MeProvider;

/**
 * Le compte connecté (CPT-04, CPT-06). Représentation « soi » de SECURITY annexe B : e-mail, rôles
 * globaux et état du second facteur ne sortent que pour le titulaire.
 *
 * Refus motivés (403, champ `code`) : `reauthentication_required` (ressaisir le mot de passe par
 * `POST /api/auth/reauthenticate`, SEC-24), `demo_locked` (compte de démonstration, DEMO-03).
 */
#[ApiResource(
    normalizationContext: Strict::OUTPUT,
    shortName: 'Me',
    operations: [
        new Get(
            uriTemplate: '/me',
            openapi: new Operation(operationId: 'getMe', summary: 'Mon compte'),
            security: "is_granted('ROLE_USER')",
            name: 'me_get',
            provider: MeProvider::class,
        ),
        new Put(
            uriTemplate: '/me',
            openapi: new Operation(operationId: 'updateMe', summary: 'Modifier mon nom affiché et ma langue'),
            security: "is_granted('ROLE_USER') and is_granted('NOT_DEMO_LOCKED')",
            input: UpdateMeInput::class,
            read: false,
            name: 'me_update',
            processor: MeProcessor::class,
        ),
        new Post(
            uriTemplate: '/me/change-email',
            status: 202,
            openapi: new Operation(operationId: 'changeMyEmail', summary: 'Demander un changement d\'adresse (effectif après vérification) ; réponse identique que l\'adresse soit prise ou non'),
            security: "is_granted('ROLE_USER') and is_granted('NOT_DEMO_LOCKED') and is_granted('RECENT_AUTH')",
            input: NewEmailInput::class,
            output: false,
            name: 'me_change_email',
            processor: MeProcessor::class,
        ),
        new Post(
            uriTemplate: '/me/change-password',
            status: 204,
            openapi: new Operation(operationId: 'changeMyPassword', summary: 'Changer mon mot de passe ; révoque mes autres sessions'),
            security: "is_granted('ROLE_USER') and is_granted('NOT_DEMO_LOCKED') and is_granted('RECENT_AUTH')",
            input: NewPasswordInput::class,
            output: false,
            name: 'me_change_password',
            processor: MeProcessor::class,
        ),
        new Post(
            uriTemplate: '/me/delete',
            status: 204,
            openapi: new Operation(operationId: 'deleteMyAccount', summary: 'Supprimer mon compte, immédiatement (CPT-06) ; 409 `has_dependents` avec la liste de ce qui bloque'),
            security: "is_granted('ROLE_USER') and is_granted('NOT_DEMO_LOCKED') and is_granted('RECENT_AUTH')",
            input: NoInput::class,
            output: false,
            name: 'me_delete',
            processor: MeProcessor::class,
        ),
    ],
    headers: Strict::NO_OFFLINE_CACHE,
    denormalizationContext: Strict::INPUT,
    strictQueryParameterValidation: true,
)]
final readonly class Me
{
    /**
     * @param list<string> $roles
     */
    public function __construct(
        #[ApiProperty(required: true)]
        public string $id,
        /** Adresse e-mail du compte, montrée à son seul titulaire. */
        #[ApiProperty(required: true)]
        public string $ownEmail,
        #[ApiProperty(required: true)]
        public string $displayName,
        #[ApiProperty(required: true)]
        public string $locale,
        /** Rôles globaux : `ROLE_USER`, et s'ils sont donnés `ROLE_ADMIN`, `ROLE_SUPER_ADMIN`. */
        #[ApiProperty(required: true)]
        public array $roles,
        /** Second facteur actif. */
        #[ApiProperty(required: true)]
        public bool $totpEnabled,
        /** Vrai pour un super-administrateur sans second facteur : à diriger vers l'activation (CPT-10). */
        #[ApiProperty(required: true)]
        public bool $totpSetupRequired,
        /** Compte de démonstration verrouillé (DEMO-03). */
        #[ApiProperty(required: true)]
        public bool $demoLocked,
        /** Fin de validité de la dernière saisie du mot de passe (SEC-24) ; nul s'il faut le ressaisir. */
        #[ApiProperty(required: true)]
        public ?\DateTimeImmutable $recentAuthUntil,
        /** Version à renvoyer lors d'une modification (FS RT-04). */
        #[ApiProperty(required: true)]
        public int $version,
        /** Indicateurs pour les menus (CPT-07, CPT-09) : super-administrateur avec second facteur actif. */
        #[ApiProperty(required: true)]
        public bool $superAdmin,
        /** Peut créer un lieu (AD, SA). */
        #[ApiProperty(required: true)]
        public bool $canCreateVenue,
        /** Peut créer un évènement dans au moins un lieu, ou partout (AD, SA) ; le détail par lieu relève du domaine. */
        #[ApiProperty(required: true)]
        public bool $canCreateEvent,
        /** Gère au moins un lieu. */
        #[ApiProperty(required: true)]
        public bool $managesVenue,
        /** Gère au moins un évènement. */
        #[ApiProperty(required: true)]
        public bool $managesEvent,
        /** Dirige au moins une équipe de bénévoles. */
        #[ApiProperty(required: true)]
        public bool $leadsTeam,
    ) {
    }
}
