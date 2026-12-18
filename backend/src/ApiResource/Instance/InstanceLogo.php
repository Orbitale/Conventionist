<?php

declare(strict_types=1);

namespace App\ApiResource\Instance;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model\MediaType;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\RequestBody;
use App\Security\Http\Strict;
use App\State\Common\InstanceLogoUploadProcessor;
use App\State\Instance\InstanceLogoProcessor;

/**
 * Logo de l'instance (INST-02) : un fichier envoyé de but `instance_logo`, sans lieu ni évènement,
 * lu par `getFile` (`/api/files/{id}`, chemin donné par `getInstance.logo`).
 * L'image envoyée devient aussitôt le logo ; l'ancienne est effacée.
 */
#[ApiResource(
    shortName: 'InstanceLogo',
    operations: [
        new Post(
            uriTemplate: '/instance/logo',
            inputFormats: ['multipart' => ['multipart/form-data']],
            status: 204,
            openapi: new Operation(operationId: 'uploadInstanceLogo', summary: 'Envoyer le logo de l\'instance', requestBody: new RequestBody(description: 'Fichier dans le champ « file »', content: new \ArrayObject(['multipart/form-data' => new MediaType(schema: new \ArrayObject(['type' => 'object', 'required' => ['file'], 'properties' => ['file' => ['type' => 'string', 'format' => 'binary']]]))]), required: true)),
            security: "is_granted('INSTANCE_ADMIN') and is_granted('NOT_DEMO_INSTANCE')",
            input: false,
            output: false,
            deserialize: false,
            name: 'instance_logo_upload',
            processor: InstanceLogoUploadProcessor::class,
        ),
        new Delete(
            uriTemplate: '/instance/logo',
            openapi: new Operation(operationId: 'removeInstanceLogo', summary: 'Retirer le logo de l\'instance'),
            security: "is_granted('INSTANCE_ADMIN') and is_granted('NOT_DEMO_INSTANCE')",
            read: false,
            name: 'instance_logo_remove',
            processor: InstanceLogoProcessor::class,
        ),
    ],
    normalizationContext: Strict::OUTPUT,
    strictQueryParameterValidation: true,
)]
final class InstanceLogo
{
}
