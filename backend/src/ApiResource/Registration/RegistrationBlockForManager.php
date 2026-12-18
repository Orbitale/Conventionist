<?php

declare(strict_types=1);

namespace App\ApiResource\Registration;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\Registration\RegistrantProcessor;
use App\State\Registration\RegistrationProvider;
use Symfony\Component\Uid\Uuid;

/**
 * Compte ou adresse bloqué pour les inscriptions de l'évènement.
 */
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/events/{id}/registration-blocks',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'listRegistrationBlocks', tags: ['Registration'], summary: 'Blocages d\'inscription de l\'évènement', description: 'Exigences : INS-12.'),
            security: Access::EVENT_READ,
            extraProperties: Deny::AS_NOT_FOUND,
            headers: Strict::NO_OFFLINE_CACHE,
        ),
        new Post(
            uriTemplate: '/events/{id}/registration-blocks',
            uriVariables: ['id'],
            input: RegistrantSelectionInput::class,
            openapi: new Operation(operationId: 'createRegistrationBlock', tags: ['Registration'], summary: 'Bloquer un compte ou une adresse pour cet évènement', description: 'Exigences : INS-12. Conflits (409) : block_exists.'),
            security: Access::EVENT_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
            headers: Strict::NO_OFFLINE_CACHE,
        ),
        new Delete(
            uriTemplate: '/registration-blocks/{id}',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'deleteRegistrationBlock', tags: ['Registration'], summary: 'Lever un blocage', description: 'Exigences : INS-12.'),
            security: Access::REGISTRATION_BLOCK_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
            headers: Strict::NO_OFFLINE_CACHE,
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: RegistrationProvider::class,
    processor: RegistrantProcessor::class,
    strictQueryParameterValidation: true,
)]
final readonly class RegistrationBlockForManager
{
    public function __construct(
        public Uuid $id,
        public \DateTimeImmutable $createdAt,
        public ?Uuid $userId = null,
        public ?string $email = null,
        public ?string $displayName = null,
    ) {
    }
}
