<?php

declare(strict_types=1);

namespace App\ApiResource\Instance;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Put;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Instance\Input\UpdateInstanceSettingsInput;
use App\Security\Http\Strict;
use App\State\Instance\InstanceSettingsProcessor;
use App\State\Instance\InstanceSettingsProvider;

/**
 * Réglages de l'instance (INST-02), réservés au super-administrateur avec second facteur actif
 * (sinon 403, motif `totp_setup_required` pour un SA sans TOTP). En démonstration, lecture seule
 * (403 `demo_locked`, DEMO-03). Le mode démonstration n'est pas un réglage (DEMO-04).
 */
#[ApiResource(
    normalizationContext: Strict::OUTPUT,
    shortName: 'InstanceSettings',
    operations: [
        new Get(
            uriTemplate: '/instance/settings',
            openapi: new Operation(operationId: 'getInstanceSettings', summary: 'Réglages de l\'instance'),
            security: "is_granted('INSTANCE_ADMIN')",
            name: 'instance_settings_get',
            provider: InstanceSettingsProvider::class,
        ),
        new Put(
            uriTemplate: '/instance/settings',
            openapi: new Operation(operationId: 'updateInstanceSettings', summary: 'Modifier les réglages de l\'instance'),
            security: "is_granted('INSTANCE_ADMIN') and is_granted('NOT_DEMO_INSTANCE')",
            input: UpdateInstanceSettingsInput::class,
            read: false,
            name: 'instance_settings_update',
            processor: InstanceSettingsProcessor::class,
        ),
    ],
    denormalizationContext: Strict::INPUT,
    strictQueryParameterValidation: true,
)]
final readonly class InstanceSettingsView
{
    public function __construct(
        #[ApiProperty(required: true)]
        public string $name,
        #[ApiProperty(required: true)]
        public ?string $contactEmail,
        #[ApiProperty(required: true)]
        public string $defaultLocale,
        #[ApiProperty(required: true)]
        public string $legalNotice,
        #[ApiProperty(required: true)]
        public string $privacyPolicy,
        #[ApiProperty(required: true)]
        public bool $registrationOpen,
        #[ApiProperty(required: true)]
        public bool $serviceWorkerEnabled,
        /** Vrai en démonstration : réglages en lecture seule. */
        #[ApiProperty(required: true)]
        public bool $readOnly,
        /** Version à renvoyer lors d'une modification (verrou optimiste). */
        #[ApiProperty(required: true)]
        public int $version,
    ) {
    }
}
