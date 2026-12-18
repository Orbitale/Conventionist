<?php

declare(strict_types=1);

namespace App\ApiResource\Instance;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Account\Input\NoInput;
use App\ApiResource\Instance\Input\GlobalRoleInput;
use App\ApiResource\Instance\Input\InviteUserInput;
use App\Security\Http\Strict;
use App\State\Instance\AdminUserProcessor;
use App\State\Instance\AdminUserProvider;

/**
 * Fiche de compte et ses actions (INST-04, INST-05), réservées au super-administrateur avec second
 * facteur actif. Donner ou retirer un rôle global exige la ré-authentification (SEC-24).
 *
 * Conflits (409) : `own_account` (personne ne modifie ses propres rôles), `last_super_admin`,
 * `super_admin_requirements` (compte vérifié, actif, second facteur actif), `already_verified`,
 * `account_inactive`.
 */
#[ApiResource(
    normalizationContext: Strict::OUTPUT,
    shortName: 'AdminUserDetail',
    operations: [
        new Get(
            uriTemplate: '/instance/users/{id}',
            openapi: new Operation(operationId: 'getUser', summary: 'Fiche de compte'),
            security: "is_granted('INSTANCE_ADMIN')",
            name: 'instance_users_get',
            provider: AdminUserProvider::class,
        ),
        new Post(
            uriTemplate: '/instance/users/invite',
            status: 202,
            openapi: new Operation(operationId: 'inviteUser', summary: 'Inviter une personne à créer son compte (lien valable 48 h) ; réponse identique que l\'adresse ait un compte ou non'),
            security: "is_granted('INSTANCE_ADMIN') and is_granted('RECENT_AUTH')",
            input: InviteUserInput::class,
            output: false,
            name: 'instance_users_invite',
            processor: AdminUserProcessor::class,
        ),
        new Post(
            uriTemplate: '/instance/users/{id}/grant-role',
            status: 200,
            openapi: new Operation(operationId: 'grantUserRole', summary: 'Donner un rôle global (ROL-05)'),
            security: "is_granted('INSTANCE_ADMIN') and is_granted('RECENT_AUTH')",
            input: GlobalRoleInput::class,
            read: false,
            name: 'instance_users_grant_role',
            processor: AdminUserProcessor::class,
        ),
        new Post(
            uriTemplate: '/instance/users/{id}/revoke-role',
            status: 200,
            openapi: new Operation(operationId: 'revokeUserRole', summary: 'Retirer un rôle global (ROL-05)'),
            security: "is_granted('INSTANCE_ADMIN') and is_granted('RECENT_AUTH')",
            input: GlobalRoleInput::class,
            read: false,
            name: 'instance_users_revoke_role',
            processor: AdminUserProcessor::class,
        ),
        new Post(
            uriTemplate: '/instance/users/{id}/resend-verification',
            status: 200,
            openapi: new Operation(operationId: 'resendUserVerification', summary: 'Renvoyer le lien de vérification'),
            security: "is_granted('INSTANCE_ADMIN')",
            input: NoInput::class,
            read: false,
            name: 'instance_users_resend_verification',
            processor: AdminUserProcessor::class,
        ),
        new Post(
            uriTemplate: '/instance/users/{id}/force-password-reset',
            status: 200,
            openapi: new Operation(operationId: 'forceUserPasswordReset', summary: 'Forcer une réinitialisation : mot de passe invalidé, sessions révoquées, lien envoyé'),
            security: "is_granted('INSTANCE_ADMIN')",
            input: NoInput::class,
            read: false,
            name: 'instance_users_force_password_reset',
            processor: AdminUserProcessor::class,
        ),
        new Post(
            uriTemplate: '/instance/users/{id}/disable',
            status: 200,
            openapi: new Operation(operationId: 'disableUser', summary: 'Désactiver un compte (ROL-07) : sessions révoquées'),
            security: "is_granted('INSTANCE_ADMIN')",
            input: NoInput::class,
            read: false,
            name: 'instance_users_disable',
            processor: AdminUserProcessor::class,
        ),
        new Post(
            uriTemplate: '/instance/users/{id}/enable',
            status: 200,
            openapi: new Operation(operationId: 'enableUser', summary: 'Réactiver un compte'),
            security: "is_granted('INSTANCE_ADMIN')",
            input: NoInput::class,
            read: false,
            name: 'instance_users_enable',
            processor: AdminUserProcessor::class,
        ),
        new Post(
            uriTemplate: '/instance/users/{id}/revoke-sessions',
            status: 200,
            openapi: new Operation(operationId: 'revokeUserSessions', summary: 'Révoquer toutes les sessions d\'un compte'),
            security: "is_granted('INSTANCE_ADMIN')",
            input: NoInput::class,
            read: false,
            name: 'instance_users_revoke_sessions',
            processor: AdminUserProcessor::class,
        ),
    ],
    headers: Strict::NO_OFFLINE_CACHE,
    denormalizationContext: Strict::INPUT,
    strictQueryParameterValidation: true,
)]
final readonly class AdminUserDetail
{
    /**
     * @param list<string>            $roles
     * @param list<AdminUserRelation> $relations
     */
    public function __construct(
        #[ApiProperty(identifier: true, required: true)]
        public string $id,
        #[ApiProperty(required: true)]
        public string $email,
        #[ApiProperty(required: true)]
        public string $displayName,
        #[ApiProperty(required: true)]
        public string $locale,
        #[ApiProperty(required: true)]
        public array $roles,
        #[ApiProperty(required: true)]
        public bool $verified,
        #[ApiProperty(required: true)]
        public bool $disabled,
        #[ApiProperty(required: true)]
        public bool $totpEnabled,
        #[ApiProperty(required: true)]
        public int $activeSessions,
        #[ApiProperty(required: true)]
        public \DateTimeImmutable $createdAt,
        #[ApiProperty(required: true)]
        public ?\DateTimeImmutable $lastLoginAt,
        /** Objets gérés, équipes dirigées, activités (fournis par chaque domaine). */
        #[ApiProperty(required: true)]
        public array $relations,
    ) {
    }
}
