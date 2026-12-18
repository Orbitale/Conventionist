<?php

declare(strict_types=1);

namespace App\ApiResource\Registration;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\OpenApi\Model\MediaType;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\Response;
use App\ApiResource\Common\Access;
use App\ApiResource\Common\ReasonInput;
use App\Entity\Enum\RegistrationOrigin;
use App\Entity\Enum\RegistrationStatus;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\Registration\RegistrationProcessor;
use App\State\Registration\RegistrationProvider;
use Symfony\Component\Uid\Uuid;

/**
 * Inscription vue par les gestionnaires (coordonnées comprises ; `X-Offline-Cache: deny`).
 */
#[ApiResource(
    operations: [
        new GetCollection(
            uriTemplate: '/events/{id}/registrations',
            uriVariables: ['id'],
            openapi: new Operation(operationId: 'listEventRegistrations', tags: ['Registration'], summary: 'Inscriptions d\'un évènement', description: 'Exigences : INS-08, PROG-11.'),
            security: Access::EVENT_READ,
            extraProperties: Deny::AS_NOT_FOUND,
            headers: Strict::NO_OFFLINE_CACHE,
            parameters: ['sessionId' => new QueryParameter(schema: ['type' => 'string', 'format' => 'uuid']), 'status' => new QueryParameter(schema: ['type' => 'string', 'enum' => ['pending', 'confirmed', 'cancelled', 'cancelled_by_organizer']]), 'search' => new QueryParameter(schema: ['type' => 'string'])],
        ),
        new Post(
            uriTemplate: '/sessions/{id}/registrations',
            uriVariables: ['id'],
            input: AddRegistrationManuallyInput::class,
            openapi: new Operation(operationId: 'addRegistrationManually', tags: ['Registration'], summary: 'Ajouter une inscription à la main', description: 'Exigences : INS-08, SEC-22. Conflits (409) : session_full.'),
            security: Access::SESSION_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
            headers: Strict::NO_OFFLINE_CACHE,
        ),
        new Post(
            uriTemplate: '/registrations/{id}/cancel',
            uriVariables: ['id'],
            status: 200,
            input: ReasonInput::class,
            openapi: new Operation(operationId: 'cancelRegistration', tags: ['Registration'], summary: 'Annuler une inscription', description: 'Exigences : INS-08, NOTIF-09.'),
            security: Access::REGISTRATION_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
            headers: Strict::NO_OFFLINE_CACHE,
        ),
        new Post(
            uriTemplate: '/registrations/{id}/check-in',
            uriVariables: ['id'],
            status: 200,
            input: AttendanceInput::class,
            openapi: new Operation(operationId: 'checkInRegistration', tags: ['Registration'], summary: 'Pointer la présence d\'un inscrit', description: 'Exigences : INS-08.'),
            security: Access::REGISTRATION_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
            headers: Strict::NO_OFFLINE_CACHE,
        ),
        new Get(
            uriTemplate: '/events/{id}/exports/registrations',
            uriVariables: ['id'],
            outputFormats: ['csv' => ['text/csv']],
            output: false,
            openapi: new Operation(operationId: 'exportEventRegistrations', tags: ['Registration'], responses: ['200' => new Response(description: 'Fichier', content: new \ArrayObject(['text/csv' => new MediaType(schema: new \ArrayObject(['type' => 'string', 'format' => 'binary']))]))], summary: 'Export CSV des inscriptions', description: 'Exigences : INS-08, SEC-08, SEC-12.'),
            security: Access::EVENT_READ,
            extraProperties: Deny::AS_NOT_FOUND,
            headers: Strict::NO_OFFLINE_CACHE,
            parameters: ['sessionId' => new QueryParameter(schema: ['type' => 'string', 'format' => 'uuid'])],
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: RegistrationProvider::class,
    processor: RegistrationProcessor::class,
    strictQueryParameterValidation: true,
)]
final readonly class RegistrationForManager
{
    /**
     * @param list<string> $companions
     */
    public function __construct(
        public Uuid $id,
        public Uuid $sessionId,
        public string $sessionTitle,
        public \DateTimeImmutable $sessionStartsAt,
        public string $name,
        public int $partySize,
        public array $companions,
        public RegistrationStatus $status,
        public RegistrationOrigin $origin,
        public bool $attended,
        public \DateTimeImmutable $createdAt,
        public int $version,
        public ?Uuid $userId = null,
        public ?string $email = null,
        public ?string $manualContact = null,
        public ?string $cancellationReason = null,
        public ?\DateTimeImmutable $confirmBefore = null,
    ) {
    }
}
