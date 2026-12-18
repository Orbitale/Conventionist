<?php

declare(strict_types=1);

namespace App\ApiResource\Account;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Account\Input\NoInput;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\Account\MyAuthSessionProcessor;
use App\State\Account\MyAuthSessionProvider;

/**
 * Mes sessions (CPT-05) : appareils connectés, révocation d'une session ou de toutes les autres.
 * La session d'un autre compte répond 404 (SEC-03).
 */
#[ApiResource(
    normalizationContext: Strict::OUTPUT,
    shortName: 'MyAuthSession',
    operations: [
        new GetCollection(
            uriTemplate: '/me/auth-sessions',
            paginationEnabled: false,
            openapi: new Operation(operationId: 'listMyAuthSessions', summary: 'Mes sessions actives (20 au plus)'),
            security: "is_granted('ROLE_USER')",
            name: 'me_sessions_list',
            provider: MyAuthSessionProvider::class,
        ),
        new Delete(
            uriTemplate: '/me/auth-sessions/{id}',
            openapi: new Operation(operationId: 'revokeMyAuthSession', summary: 'Révoquer une de mes sessions'),
            security: "is_granted('ROLE_USER')",
            name: 'me_sessions_revoke',
            provider: MyAuthSessionProvider::class,
            processor: MyAuthSessionProcessor::class,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
        new Post(
            uriTemplate: '/me/auth-sessions/revoke-others',
            status: 204,
            openapi: new Operation(operationId: 'revokeMyOtherAuthSessions', summary: 'Révoquer toutes mes autres sessions, après ré-authentification'),
            security: "is_granted('ROLE_USER') and is_granted('NOT_DEMO_LOCKED') and is_granted('RECENT_AUTH')",
            input: NoInput::class,
            output: false,
            name: 'me_sessions_revoke_others',
            processor: MyAuthSessionProcessor::class,
        ),
    ],
    headers: Strict::NO_OFFLINE_CACHE,
    denormalizationContext: Strict::INPUT,
    strictQueryParameterValidation: true,
)]
final readonly class MyAuthSession
{
    public function __construct(
        #[ApiProperty(identifier: true, required: true)]
        public string $id,
        /** `web` (navigateur) ou `app` (application). */
        #[ApiProperty(required: true)]
        public string $transport,
        /** Description de l'appareil (texte brut). */
        #[ApiProperty(required: true)]
        public string $device,
        #[ApiProperty(required: true)]
        public \DateTimeImmutable $createdAt,
        #[ApiProperty(required: true)]
        public \DateTimeImmutable $lastActiveAt,
        #[ApiProperty(required: true)]
        public \DateTimeImmutable $expiresAt,
        /** Vrai pour la session qui fait la requête. */
        #[ApiProperty(required: true)]
        public bool $current,
    ) {
    }
}
