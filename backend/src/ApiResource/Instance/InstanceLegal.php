<?php

declare(strict_types=1);

namespace App\ApiResource\Instance;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\OpenApi\Model\Operation;
use App\Security\Http\Strict;
use App\State\Instance\InstanceSettingsProvider;

/**
 * Textes légaux de l'instance (INST-02), publics. Texte mis en forme : assaini à l'écriture par le
 * serveur, et à réassainir au rendu par le client (SEC-08, SEC-20).
 */
#[ApiResource(
    shortName: 'InstanceLegal',
    operations: [
        new Get(
            uriTemplate: '/instance/legal',
            openapi: new Operation(operationId: 'getInstanceLegal', summary: 'Mentions légales et politique de confidentialité'),
            security: "is_granted('PUBLIC_ACCESS')",
            name: 'instance_legal',
            provider: InstanceSettingsProvider::class,
        ),
    ],
    normalizationContext: Strict::OUTPUT,
    strictQueryParameterValidation: true,
)]
final readonly class InstanceLegal
{
    public function __construct(
        #[ApiProperty(required: true)]
        public string $legalNotice,
        #[ApiProperty(required: true)]
        public string $privacyPolicy,
    ) {
    }
}
