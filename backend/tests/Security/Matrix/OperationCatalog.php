<?php

declare(strict_types=1);

namespace App\Tests\Security\Matrix;

use ApiPlatform\Metadata\NotExposed;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\Factory\ResourceNameCollectionFactoryInterface;
use ApiPlatform\OpenApi\Model\Operation as OpenApiOperation;
use App\Security\Http\Deny;
use App\State\NotImplemented\NotImplementedProcessor;
use App\State\NotImplemented\NotImplementedProvider;
use App\Tests\Security\Tooling\Services;
use Psr\Container\ContainerInterface;

/**
 * Opérations d'API de l'application, lues dans les métadonnées d'API Platform et indexées par
 * `operationId`.
 */
final class OperationCatalog
{
    /** @var array<string, array{operationId: string, route: string, method: string, path: string, class: string, implemented: bool, notFoundOnDenial: bool, multipart: bool, binary: bool}> */
    private array $operations = [];

    public function __construct(ContainerInterface $container)
    {
        $names = Services::get($container, ResourceNameCollectionFactoryInterface::class, 'api_platform.metadata.resource.name_collection_factory');
        $metadata = Services::get($container, ResourceMetadataCollectionFactoryInterface::class, 'api_platform.metadata.resource.metadata_collection_factory');

        foreach ($names->create() as $class) {
            if (!str_starts_with($class, 'App\\')) {
                continue;
            }
            foreach ($metadata->create($class) as $resource) {
                foreach ($resource->getOperations() ?? [] as $operation) {
                    if ($operation instanceof NotExposed) {
                        continue;
                    }
                    $openapi = $operation->getOpenapi();
                    $operationId = $openapi instanceof OpenApiOperation ? $openapi->getOperationId() : null;
                    $route = (string) $operation->getName();
                    $operationId ??= $route;
                    if (isset($this->operations[$operationId])) {
                        throw new \LogicException(\sprintf('operationId en double : %s', $operationId));
                    }

                    $method = $operation->getMethod();
                    $safe = \in_array($method, ['GET', 'HEAD'], true);
                    // Opération « non implémentée » : son traitement est encore celui du contrat (501).
                    $implemented = $safe
                        ? NotImplementedProvider::class !== $operation->getProvider()
                        : NotImplementedProcessor::class !== $operation->getProcessor();

                    $this->operations[$operationId] = [
                        'operationId' => $operationId,
                        'route' => $route,
                        'method' => $method,
                        'path' => '/api'.preg_replace('/\{\._format\}$/', '', (string) $operation->getUriTemplate()),
                        'class' => $class,
                        'implemented' => $implemented,
                        'notFoundOnDenial' => true === ($operation->getExtraProperties()[array_key_first(Deny::AS_NOT_FOUND)] ?? false),
                        'multipart' => isset(($operation->getInputFormats() ?? [])['multipart']),
                        // Sortie non JSON (image, PDF, CSV) : la matrice ne compare pas de champs et accepte tout type.
                        'binary' => self::isBinary($operation->getOutputFormats()),
                    ];
                }
            }
        }
    }

    /**
     * @return array<string, array{operationId: string, route: string, method: string, path: string, class: string, implemented: bool, notFoundOnDenial: bool, multipart: bool, binary: bool}>
     */
    public function all(): array
    {
        return $this->operations;
    }

    /**
     * @return array{operationId: string, route: string, method: string, path: string, class: string, implemented: bool, notFoundOnDenial: bool, multipart: bool, binary: bool}
     */
    public function get(string $operationId): array
    {
        return $this->operations[$operationId] ?? throw new \InvalidArgumentException(\sprintf('Aucune opération d\'API ne porte l\'operationId « %s ».', $operationId));
    }

    /**
     * @return array{operationId: string, route: string, method: string, path: string, class: string, implemented: bool, notFoundOnDenial: bool, multipart: bool, binary: bool}|null
     */
    public function byRoute(string $route): ?array
    {
        return array_find($this->operations, static fn (array $o): bool => $o['route'] === $route);
    }

    /**
     * Vrai si l'opération ne sort aucun format JSON (image, PDF, CSV).
     */
    private static function isBinary(mixed $outputFormats): bool
    {
        return \is_array($outputFormats) && [] !== $outputFormats && [] === array_intersect(array_keys($outputFormats), ['jsonld', 'json', 'jsonproblem', 'problem']);
    }
}
