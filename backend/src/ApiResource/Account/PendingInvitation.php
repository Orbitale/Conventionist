<?php

declare(strict_types=1);

namespace App\ApiResource\Account;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Account\Input\InviteInput;
use App\Security\Http\Strict;
use App\State\Account\PendingInvitationProcessor;
use App\State\Account\PendingInvitationProvider;

/**
 * Invitations en attente d'un objet, vues par ceux qui le gèrent (ROL-04) : la liste ne montre que
 * l'adresse saisie (annexe B). API commune à tous les types d'invitation ; le droit d'inviter est
 * celui que le type exige sur l'objet (gestionnaire du lieu, de l'évènement, animateur de
 * l'activité…) : sans ce droit, ou si l'objet est inconnu, la réponse est 404.
 *
 * Inviter répond toujours 202 sans corps, que l'adresse ait un compte ou non (SEC-22). Pour les
 * types de gestionnaire, inviter et révoquer exigent la ré-authentification (403
 * `reauthentication_required`). 10 invitations par heure et par compte.
 */
#[ApiResource(
    normalizationContext: Strict::OUTPUT,
    shortName: 'PendingInvitation',
    operations: [
        new GetCollection(
            uriTemplate: '/invitations',
            paginationEnabled: false,
            openapi: new Operation(operationId: 'listPendingInvitations', summary: 'Invitations en attente d\'un objet'),
            security: "is_granted('ROLE_USER')",
            name: 'invitations_list',
            provider: PendingInvitationProvider::class,
            parameters: [
                'type' => new QueryParameter(schema: ['type' => 'string'], description: 'Code du type d\'invitation', required: true),
                'targetId' => new QueryParameter(schema: ['type' => 'string', 'format' => 'uuid'], description: 'Identifiant de l\'objet', required: true),
            ],
        ),
        new Post(
            uriTemplate: '/invitations',
            status: 202,
            openapi: new Operation(operationId: 'invite', summary: 'Inviter une adresse à un rôle sur un objet ; réponse identique que l\'adresse ait un compte ou non'),
            security: "is_granted('ROLE_USER')",
            input: InviteInput::class,
            output: false,
            validate: false,
            name: 'invitations_create',
            read: true,
            provider: PendingInvitationProvider::class,
            processor: PendingInvitationProcessor::class,
        ),
        new Delete(
            uriTemplate: '/invitations/{id}',
            openapi: new Operation(operationId: 'revokeInvitation', summary: 'Révoquer une invitation en attente'),
            security: "is_granted('ROLE_USER')",
            name: 'invitations_revoke',
            provider: PendingInvitationProvider::class,
            processor: PendingInvitationProcessor::class,
        ),
    ],
    headers: Strict::NO_OFFLINE_CACHE,
    denormalizationContext: Strict::INPUT,
    strictQueryParameterValidation: true,
)]
final readonly class PendingInvitation
{
    public function __construct(
        #[ApiProperty(identifier: true, required: true)]
        public string $id,
        #[ApiProperty(required: true)]
        public string $type,
        #[ApiProperty(required: true)]
        public string $targetId,
        /** Adresse saisie (forme canonique) : seule donnée montrée sur l'invité. */
        #[ApiProperty(required: true)]
        public string $email,
        #[ApiProperty(required: true)]
        public \DateTimeImmutable $createdAt,
        #[ApiProperty(required: true)]
        public \DateTimeImmutable $expiresAt,
    ) {
    }
}
