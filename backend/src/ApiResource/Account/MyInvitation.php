<?php

declare(strict_types=1);

namespace App\ApiResource\Account;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Account\Input\LinkTokenInput;
use App\ApiResource\Account\Input\NoInput;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\Account\MyInvitationProcessor;
use App\State\Account\MyInvitationProvider;

/**
 * Invitations à un rôle contextuel reçues (ROL-04, CPT-07). Le droit n'existe qu'après acceptation
 * par un compte connecté et vérifié **à l'adresse de l'invitation** (SEC-22) : sinon 403
 * `invitation_address_mismatch`. Une invitation d'une autre adresse répond 404.
 *
 * La page ouverte par le lien de l'e-mail appelle `preview` (public : type et nom de l'objet
 * seulement) puis, sur action explicite, `accept` avec le jeton.
 */
#[ApiResource(
    normalizationContext: Strict::OUTPUT,
    shortName: 'MyInvitation',
    operations: [
        new GetCollection(
            uriTemplate: '/me/invitations',
            paginationEnabled: false,
            openapi: new Operation(operationId: 'listMyInvitations', summary: 'Invitations en attente adressées à mon compte'),
            security: "is_granted('ROLE_USER')",
            name: 'me_invitations_list',
            provider: MyInvitationProvider::class,
        ),
        new Post(
            uriTemplate: '/me/invitations/{id}/accept',
            status: 204,
            openapi: new Operation(operationId: 'acceptMyInvitation', summary: 'Accepter une invitation adressée à mon compte'),
            security: "is_granted('ROLE_USER')",
            input: NoInput::class,
            output: false,
            read: true,
            name: 'me_invitations_accept',
            provider: MyInvitationProvider::class,
            processor: MyInvitationProcessor::class,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/me/invitations/{id}/decline',
            status: 204,
            openapi: new Operation(operationId: 'declineMyInvitation', summary: 'Décliner une invitation adressée à mon compte'),
            security: "is_granted('ROLE_USER')",
            input: NoInput::class,
            output: false,
            read: true,
            name: 'me_invitations_decline',
            provider: MyInvitationProvider::class,
            processor: MyInvitationProcessor::class,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/invitations/preview',
            status: 200,
            openapi: new Operation(operationId: 'previewInvitation', summary: 'Lire une invitation par le jeton de son lien, sans l\'accepter'),
            security: "is_granted('PUBLIC_ACCESS')",
            input: LinkTokenInput::class,
            name: 'invitations_preview',
            processor: MyInvitationProcessor::class,
        ),
        new Post(
            uriTemplate: '/invitations/accept',
            status: 204,
            openapi: new Operation(operationId: 'acceptInvitation', summary: 'Accepter une invitation par le jeton de son lien, en étant connecté à l\'adresse invitée'),
            security: "is_granted('ROLE_USER')",
            input: LinkTokenInput::class,
            output: false,
            name: 'invitations_accept',
            read: true,
            provider: MyInvitationProvider::class,
            processor: MyInvitationProcessor::class,
        ),
    ],
    headers: Strict::NO_OFFLINE_CACHE,
    denormalizationContext: Strict::INPUT,
    strictQueryParameterValidation: true,
)]
final readonly class MyInvitation
{
    public function __construct(
        #[ApiProperty(identifier: true, required: true)]
        public string $id,
        /** Code du rôle proposé : `venue_manager`, `event_manager`, `team_lead`, `co_host`… */
        #[ApiProperty(required: true)]
        public string $type,
        /** Nom de l'objet concerné (80 caractères au plus). */
        #[ApiProperty(required: true)]
        public string $objectName,
        #[ApiProperty(required: true)]
        public \DateTimeImmutable $expiresAt,
    ) {
    }
}
