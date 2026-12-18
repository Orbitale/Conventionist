<?php

declare(strict_types=1);

namespace App\ApiResource\Account;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use ApiPlatform\OpenApi\Model\Operation;
use App\ApiResource\Account\Input\NoInput;
use App\ApiResource\Account\Input\TotpCodeInput;
use App\Security\Http\Strict;
use App\State\Account\TotpProcessor;

/**
 * Second facteur TOTP (CPT-10, SEC-26). Activation en deux temps : `setup` renvoie le secret
 * (affiché une seule fois), `enable` le confirme par un premier code et renvoie les 10 codes de
 * secours (affichés une seule fois). Activer ou retirer exige la ré-authentification. Un
 * super-administrateur ne peut pas retirer son second facteur (409 `totp_required_for_role`).
 */
#[ApiResource(
    normalizationContext: Strict::OUTPUT,
    shortName: 'Totp',
    operations: [
        new Post(
            uriTemplate: '/me/totp/setup',
            status: 200,
            openapi: new Operation(operationId: 'setupTotp', summary: 'Démarrer l\'activation du second facteur : secret et URI à afficher'),
            security: "is_granted('ROLE_USER') and is_granted('NOT_DEMO_LOCKED') and is_granted('RECENT_AUTH')",
            input: NoInput::class,
            name: 'me_totp_setup',
            processor: TotpProcessor::class,
        ),
        new Post(
            uriTemplate: '/me/totp/enable',
            status: 200,
            openapi: new Operation(operationId: 'enableTotp', summary: 'Confirmer l\'activation par un premier code ; renvoie les codes de secours'),
            security: "is_granted('ROLE_USER') and is_granted('NOT_DEMO_LOCKED') and is_granted('RECENT_AUTH')",
            input: TotpCodeInput::class,
            name: 'me_totp_enable',
            processor: TotpProcessor::class,
        ),
        new Post(
            uriTemplate: '/me/totp/disable',
            status: 204,
            openapi: new Operation(operationId: 'disableTotp', summary: 'Retirer le second facteur'),
            security: "is_granted('ROLE_USER') and is_granted('NOT_DEMO_LOCKED') and is_granted('RECENT_AUTH')",
            input: NoInput::class,
            output: false,
            name: 'me_totp_disable',
            processor: TotpProcessor::class,
        ),
    ],
    headers: Strict::NO_OFFLINE_CACHE,
    denormalizationContext: Strict::INPUT,
    strictQueryParameterValidation: true,
)]
final readonly class Totp
{
    /**
     * @param list<string> $recoveryCodes
     */
    public function __construct(
        /** Secret en base32 (réponse de `setup` seulement, sinon nul). */
        #[ApiProperty(required: true)]
        public ?string $secret,
        /** URI `otpauth://` à présenter en QR code (réponse de `setup` seulement, sinon nul). */
        #[ApiProperty(required: true)]
        public ?string $uri,
        /** Codes de secours à usage unique (réponse de `enable` seulement, sinon vide). */
        #[ApiProperty(required: true)]
        public array $recoveryCodes,
    ) {
    }
}
