<?php

declare(strict_types=1);

namespace App\ApiResource\Instance;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\OpenApi\Model\Operation;
use App\Security\Http\Strict;
use App\State\Instance\AdminUserProvider;

/**
 * Compte vu par un super-administrateur, dans la liste des utilisateurs (INST-03). Jamais mis en
 * cache hors ligne (SEC-15).
 */
#[ApiResource(
    shortName: 'AdminUser',
    operations: [
        new GetCollection(
            uriTemplate: '/instance/users',
            openapi: new Operation(operationId: 'listUsers', summary: 'Utilisateurs de l\'instance : recherche, filtres, pagination'),
            security: "is_granted('INSTANCE_ADMIN')",
            name: 'instance_users_list',
            provider: AdminUserProvider::class,
            parameters: [
                'q' => new QueryParameter(schema: ['type' => 'string', 'maxLength' => 254], description: 'Recherche dans le nom affiché et l\'adresse e-mail'),
                'role' => new QueryParameter(schema: ['type' => 'string', 'enum' => ['none', 'ROLE_ADMIN', 'ROLE_SUPER_ADMIN']], description: 'Rôle global'),
                'verified' => new QueryParameter(schema: ['type' => 'boolean'], description: 'Adresse vérifiée ou non'),
                'disabled' => new QueryParameter(schema: ['type' => 'boolean'], description: 'Compte désactivé ou non'),
            ],
        ),
    ],
    headers: Strict::NO_OFFLINE_CACHE,
    normalizationContext: Strict::OUTPUT,
    strictQueryParameterValidation: true,
)]
final readonly class AdminUser
{
    /**
     * @param list<string> $roles
     */
    public function __construct(
        #[ApiProperty(identifier: true, required: true)]
        public string $id,
        #[ApiProperty(required: true)]
        public string $email,
        #[ApiProperty(required: true)]
        public string $displayName,
        /** Rôles globaux stockés (`ROLE_ADMIN`, `ROLE_SUPER_ADMIN`). */
        #[ApiProperty(required: true)]
        public array $roles,
        #[ApiProperty(required: true)]
        public bool $verified,
        #[ApiProperty(required: true)]
        public bool $disabled,
        #[ApiProperty(required: true)]
        public bool $totpEnabled,
        #[ApiProperty(required: true)]
        public \DateTimeImmutable $createdAt,
        #[ApiProperty(required: true)]
        public ?\DateTimeImmutable $lastLoginAt,
    ) {
    }
}
