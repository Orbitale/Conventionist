<?php

declare(strict_types=1);

namespace App\ApiResource\Instance;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\OpenApi\Model\Operation;
use App\Security\Http\Strict;
use App\State\Instance\InstanceProvider;

/**
 * Description publique de l'instance (ARCHITECTURE §3.2, INST-08), lue par le site et par
 * l'application mobile avant toute autre requête.
 *
 * Tous les champs sont toujours présents : `required: true` les rend non optionnels dans
 * l'OpenAPI, donc dans les types du client généré (à reproduire sur les classes de sortie).
 */
#[ApiResource(
    shortName: 'Instance',
    operations: [
        new Get(
            uriTemplate: '/instance',
            openapi: new Operation(operationId: 'getInstance', summary: 'Description publique de l\'instance'),
            security: "is_granted('PUBLIC_ACCESS')",
            provider: InstanceProvider::class,
        ),
    ],
    normalizationContext: Strict::OUTPUT,
    strictQueryParameterValidation: true,
)]
final readonly class Instance
{
    /**
     * @param non-empty-list<string> $locales
     * @param list<DemoAccount>      $demoAccounts
     */
    public function __construct(
        /** Nom affiché de l'instance. */
        #[ApiProperty(required: true)]
        public string $name,
        /** Version de l'API (semver). */
        #[ApiProperty(required: true)]
        public string $version,
        /** Version minimale du client (site ou application) acceptée par cette API. */
        #[ApiProperty(required: true)]
        public string $minClientVersion,
        /** Langues proposées, la première étant la langue par défaut. */
        #[ApiProperty(required: true)]
        public array $locales,
        /** Vrai si l'instance est une démonstration (données réinitialisées périodiquement). */
        #[ApiProperty(required: true)]
        public bool $demo,
        /** Chemin du logo servi par cette instance (`/api/files/…`), ou nul. */
        #[ApiProperty(required: true)]
        public ?string $logo,
        /** Vrai si la création publique de comptes est ouverte (INST-02) ; toujours faux en démonstration. */
        #[ApiProperty(required: true)]
        public bool $registrationOpen,
        /** Coupe-circuit du service worker (SEC-15) : `off` = le client le désinscrit. */
        #[ApiProperty(required: true, openapiContext: ['enum' => ['on', 'off']])]
        public string $serviceWorker,
        /** E-mail de contact de l'instance, ou nul. */
        #[ApiProperty(required: true)]
        public ?string $contactEmail,
        /** Comptes de démonstration à afficher sur la page de connexion (DEMO-02) ; vide hors démonstration. */
        #[ApiProperty(required: true)]
        public array $demoAccounts,
        /** Prochaine réinitialisation des données (DEMO-02), ou nul hors démonstration. */
        #[ApiProperty(required: true)]
        public ?\DateTimeImmutable $demoResetAt,
    ) {
    }
}
