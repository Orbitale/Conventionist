<?php

declare(strict_types=1);

namespace App\ApiResource\Account;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Account\Input\NoInput;
use App\Security\Http\Strict;
use App\State\Account\MeProcessor;

/**
 * Fichier « Mes données » (CPT-06) : les données saisies par ou sur le compte, hors notes internes
 * et hors données d'autres personnes. Jamais mis en cache.
 */
#[ApiResource(
    normalizationContext: Strict::OUTPUT,
    shortName: 'MyData',
    operations: [
        new Post(
            uriTemplate: '/me/data-export',
            status: 200,
            openapi: new Operation(operationId: 'exportMyData', summary: 'Télécharger mes données (JSON), après ré-authentification ; 10 par heure'),
            security: "is_granted('ROLE_USER') and is_granted('RECENT_AUTH')",
            input: NoInput::class,
            name: 'me_data_export',
            processor: MeProcessor::class,
        ),
    ],
    headers: Strict::NO_OFFLINE_CACHE,
    denormalizationContext: Strict::INPUT,
    strictQueryParameterValidation: true,
)]
final readonly class MyData
{
    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        /** Une section par domaine : `account`, `sessions`, `invitations`, puis celles des domaines. */
        #[ApiProperty(required: true, openapiContext: ['type' => 'object', 'additionalProperties' => true])]
        public array $data,
    ) {
    }
}
