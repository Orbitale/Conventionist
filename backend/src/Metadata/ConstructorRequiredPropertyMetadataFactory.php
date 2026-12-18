<?php

declare(strict_types=1);

namespace App\Metadata;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\Property\Factory\PropertyMetadataFactoryInterface;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;

/**
 * Contrat d'API : dans les classes de `App\ApiResource`, une propriété portée par un paramètre de
 * constructeur **sans valeur par défaut et non nullable** est `required` dans l'OpenAPI, donc non
 * optionnelle dans les types du client généré.
 *
 * Cela remplace un `#[ApiProperty(required: true)]` sur chaque champ : la signature du
 * constructeur fait foi. Un champ facultatif est nullable avec `= null` (sortie : omis s'il est
 * nul) ou porte une valeur par défaut (entrée).
 */
#[AsDecorator('api_platform.metadata.property.metadata_factory')]
final class ConstructorRequiredPropertyMetadataFactory implements PropertyMetadataFactoryInterface
{
    /** @var array<class-string, array<string, true>> */
    private array $mandatory = [];

    public function __construct(
        #[AutowireDecorated]
        private readonly PropertyMetadataFactoryInterface $decorated,
    ) {
    }

    public function create(string $resourceClass, string $property, array $options = []): ApiProperty
    {
        $metadata = $this->decorated->create($resourceClass, $property, $options);

        if (!str_starts_with($resourceClass, 'App\\ApiResource\\') || !class_exists($resourceClass)) {
            return $metadata;
        }

        return isset($this->mandatoryParameters($resourceClass)[$property]) ? $metadata->withRequired(true) : $metadata;
    }

    /**
     * @param class-string $class
     *
     * @return array<string, true>
     */
    private function mandatoryParameters(string $class): array
    {
        if (isset($this->mandatory[$class])) {
            return $this->mandatory[$class];
        }

        $mandatory = [];
        foreach (new \ReflectionClass($class)->getConstructor()?->getParameters() ?? [] as $parameter) {
            if ($parameter->isPromoted() && !$parameter->isDefaultValueAvailable() && !$parameter->allowsNull()) {
                $mandatory[$parameter->getName()] = true;
            }
        }

        return $this->mandatory[$class] = $mandatory;
    }
}
