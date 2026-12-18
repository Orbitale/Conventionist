<?php

declare(strict_types=1);

namespace App\Security\Metadata;

use ApiPlatform\Metadata\NotExposed;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceMetadataCollection;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;

/**
 * Refus par défaut (SEC-01, ARCHITECTURE §3.3).
 *
 * Toute opération d'API doit déclarer une expression `security`. Une opération publique le dit
 * explicitement : `security: "is_granted('PUBLIC_ACCESS')"`. Une opération sans règle lève une
 * exception dès que les métadonnées sont construites, c'est-à-dire au chargement des routes :
 * `bin/console cache:clear` échoue, et l'application ne démarre pas.
 *
 * Placé juste sous le cache de métadonnées d'API Platform (priorité -10) : il voit les opérations
 * dans leur état final, valeurs par défaut comprises.
 */
#[AsDecorator('api_platform.metadata.resource.metadata_collection_factory', priority: -5)]
final readonly class DenyByDefaultResourceMetadataCollectionFactory implements ResourceMetadataCollectionFactoryInterface
{
    private const string NOT_EXPOSED_CONTROLLER = 'api_platform.action.not_exposed';

    public function __construct(
        #[AutowireDecorated]
        private ResourceMetadataCollectionFactoryInterface $decorated,
    ) {
    }

    public function create(string $resourceClass): ResourceMetadataCollection
    {
        $collection = $this->decorated->create($resourceClass);

        // Ressources internes d'API Platform (représentation des erreurs) : hors périmètre.
        if (str_starts_with($resourceClass, 'ApiPlatform\\')) {
            return $collection;
        }

        foreach ($collection as $resource) {
            foreach ($resource->getOperations() ?? [] as $name => $operation) {
                // Opération technique ajoutée par API Platform aux ressources sans lecture
                // unitaire : sa route répond toujours 404, elle n'expose rien. L'exemption ne vaut
                // que pour ce contrôleur-là : un `NotExposed` détourné vers un autre contrôleur
                // reste soumis à la règle.
                if ($operation instanceof NotExposed && self::NOT_EXPOSED_CONTROLLER === $operation->getController()) {
                    continue;
                }
                $security = $operation->getSecurity();
                if (null === $security || '' === trim((string) $security)) {
                    throw new MissingSecurityRuleException($resourceClass, (string) $name);
                }
            }
        }

        return $collection;
    }
}
