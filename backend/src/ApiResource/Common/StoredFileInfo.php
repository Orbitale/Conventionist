<?php

declare(strict_types=1);

namespace App\ApiResource\Common;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\OpenApi\Model\MediaType;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\RequestBody;
use ApiPlatform\OpenApi\Model\Response;
use App\Security\Http\Deny;
use App\Security\Http\Strict;
use App\State\Common\FileProvider;
use App\State\Common\SubjectProvider;
use App\State\Common\VenueFileProcessor;
use App\State\Event\EventFileProcessor;
use App\State\NotImplemented\NotImplementedProcessor;
use App\State\NotImplemented\NotImplementedProvider;
use Symfony\Component\Uid\Uuid;

/**
 * Fichier envoyé (image réencodée, SEC-10). Le contenu se lit par `getFile`, toujours par la
 * couche réseau (jamais d'URL portant un jeton).
 */
#[ApiResource(
    operations: [
        new Get(
            uriTemplate: '/files/{id}',
            uriVariables: ['id'],
            outputFormats: ['jpeg' => ['image/jpeg'], 'png' => ['image/png'], 'webp' => ['image/webp']],
            output: false,
            openapi: new Operation(operationId: 'getFile', tags: ['Common'], responses: ['200' => new Response(description: 'Fichier', content: new \ArrayObject(['image/jpeg' => new MediaType(schema: new \ArrayObject(['type' => 'string', 'format' => 'binary'])), 'image/png' => new MediaType(schema: new \ArrayObject(['type' => 'string', 'format' => 'binary'])), 'image/webp' => new MediaType(schema: new \ArrayObject(['type' => 'string', 'format' => 'binary']))]))], summary: 'Contenu d\'un fichier envoyé (image)', description: 'Exigences : SEC-10, PLAN-02, EVT-04, HL-05.'),
            security: Access::FILE_READ,
            extraProperties: Deny::AS_NOT_FOUND,
            provider: FileProvider::class,
        ),
        new Post(
            uriTemplate: '/venues/{id}/files',
            uriVariables: ['id'],
            inputFormats: ['multipart' => ['multipart/form-data']],
            input: false,
            deserialize: false,
            openapi: new Operation(operationId: 'uploadVenueFile', tags: ['Common'], summary: 'Envoyer une image de fond de plan', description: 'Exigences : PLAN-02, SEC-10. Conflits (409) : quota_exceeded.', requestBody: new RequestBody(description: 'Fichier dans le champ « file »', content: new \ArrayObject(['multipart/form-data' => new MediaType(schema: new \ArrayObject(['type' => 'object', 'required' => ['file'], 'properties' => ['file' => ['type' => 'string', 'format' => 'binary']]]))]), required: true)),
            security: Access::VENUE_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
            provider: SubjectProvider::class,
            processor: VenueFileProcessor::class,
        ),
        new Post(
            uriTemplate: '/events/{id}/files',
            uriVariables: ['id'],
            inputFormats: ['multipart' => ['multipart/form-data']],
            input: false,
            deserialize: false,
            openapi: new Operation(operationId: 'uploadEventFile', tags: ['Common'], summary: 'Envoyer une image de couverture ou un logo de badge', description: 'Exigences : EVT-04, BADGE-04, SEC-10. Conflits (409) : quota_exceeded.', requestBody: new RequestBody(description: 'Fichier dans le champ « file »', content: new \ArrayObject(['multipart/form-data' => new MediaType(schema: new \ArrayObject(['type' => 'object', 'required' => ['file'], 'properties' => ['file' => ['type' => 'string', 'format' => 'binary']]]))]), required: true)),
            security: Access::EVENT_MANAGE,
            extraProperties: Deny::AS_NOT_FOUND,
            parameters: ['purpose' => new QueryParameter(schema: ['type' => 'string', 'enum' => ['event_cover', 'badge_logo']], required: true)],
            provider: SubjectProvider::class,
            processor: EventFileProcessor::class,
        ),
    ],
    denormalizationContext: Strict::INPUT,
    collectDenormalizationErrors: true,
    security: Access::DENY,
    provider: NotImplementedProvider::class,
    processor: NotImplementedProcessor::class,
    strictQueryParameterValidation: true,
)]
final readonly class StoredFileInfo
{
    public function __construct(
        public Uuid $id,
        public string $mimeType,
        public int $width,
        public int $height,
        public int $size,
    ) {
    }
}
