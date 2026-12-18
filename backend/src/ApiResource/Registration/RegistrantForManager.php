<?php

declare(strict_types=1);

namespace App\ApiResource\Registration;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Common\Access;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\Registration\RegistrantProcessor;
use App\State\Registration\RegistrationProvider;
use Symfony\Component\Uid\Uuid;

/**
 * Personne inscrite à un évènement (compte ou adresse), avec le cumul de ses inscriptions
 * (INS-12).
 */
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/events/{id}/registrants',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'listEventRegistrants', tags: ['Registration'], summary: 'Inscriptions regroupées par personne', description: 'Exigences : INS-12.'),
            security: Access::EVENT_READ,
            extraProperties: Deny::AS_NOT_FOUND,
            headers: Strict::NO_OFFLINE_CACHE,
            parameters: ['search' => new QueryParameter(schema: ['type' => 'string'])],
        ),
        new Post(
            uriTemplate: '/events/{id}/registrants/cancel-all',
            uriVariables: ['id'],
            status: 200,
            output: RegistrationBulkResult::class,
            input: RegistrantSelectionInput::class,
            openapi: new Operation(operationId: 'cancelRegistrantRegistrations', tags: ['Registration'], summary: 'Annuler toutes les inscriptions à venir d\'une personne', description: 'Exigences : INS-12, NOTIF-09.'),
            security: Access::EVENT_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: RegistrationProvider::class,
    processor: RegistrantProcessor::class,
    strictQueryParameterValidation: true,
)]
final readonly class RegistrantForManager
{
    public function __construct(
        public string $name,
        public int $registrationCount,
        public int $seatCount,
        public bool $blocked,
        public ?Uuid $userId = null,
        public ?string $email = null,
    ) {
    }
}
