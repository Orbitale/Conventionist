<?php

declare(strict_types=1);

namespace App\Tests\Security;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\NotExposed;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceMetadataCollection;
use App\Security\Metadata\DenyByDefaultResourceMetadataCollectionFactory;
use App\Security\Metadata\MissingSecurityRuleException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * SEC-01 : une opération sans règle `security` empêche l'application de démarrer.
 */
final class DenyByDefaultTest extends KernelTestCase
{
    public function testAnOperationWithoutSecurityRuleIsRejected(): void
    {
        $factory = $this->factoryReturning('App\ApiResource\Fake\Thing', [
            'read' => new Get(security: "is_granted('PUBLIC_ACCESS')"),
            'list' => new GetCollection(),
        ]);

        $this->expectException(MissingSecurityRuleException::class);
        $this->expectExceptionMessageMatches('/« list ».*Thing/');

        $factory->create('App\ApiResource\Fake\Thing');
    }

    public function testAnEmptySecurityRuleIsRejected(): void
    {
        $factory = $this->factoryReturning('App\ApiResource\Fake\Thing', ['read' => new Get(security: '  ')]);

        $this->expectException(MissingSecurityRuleException::class);

        $factory->create('App\ApiResource\Fake\Thing');
    }

    public function testExplicitRulesAreAccepted(): void
    {
        $factory = $this->factoryReturning('App\ApiResource\Fake\Thing', [
            'read' => new Get(security: "is_granted('PUBLIC_ACCESS')"),
            'list' => new GetCollection(security: "is_granted('ROLE_USER')"),
        ]);

        self::assertCount(1, $factory->create('App\ApiResource\Fake\Thing'));
    }

    public function testTheGuardDecoratesTheRealMetadataFactoryAndEveryDeclaredOperationHasARule(): void
    {
        $container = self::getContainer();
        $names = $container->get('api_platform.metadata.resource.name_collection_factory');
        $metadata = $container->get('api_platform.metadata.resource.metadata_collection_factory');

        // Le décorateur est bien dans la chaîne réelle : sans lui, ce test ne prouverait rien.
        self::assertTrue($this->chainContainsGuard($metadata), 'Le garde SEC-01 ne décore pas la fabrique de métadonnées.');

        $checked = 0;
        foreach ($names->create() as $resourceClass) {
            if (!str_starts_with($resourceClass, 'App\\')) {
                continue;
            }
            foreach ($metadata->create($resourceClass) as $resource) {
                foreach ($resource->getOperations() ?? [] as $name => $operation) {
                    if ($operation instanceof NotExposed) {
                        // Opération technique ajoutée par API Platform aux ressources sans lecture
                        // d'élément : sa route répond toujours 404, elle n'expose rien.
                        self::assertSame('api_platform.action.not_exposed', $operation->getController());
                        continue;
                    }
                    self::assertNotEmpty($operation->getSecurity(), \sprintf('%s (%s) sans règle security', $resourceClass, $name));
                    ++$checked;
                }
            }
        }

        self::assertGreaterThan(0, $checked);
    }

    public function testTheTechnicalNotExposedOperationIsIgnored(): void
    {
        $factory = $this->factoryReturning('App\ApiResource\Fake\Thing', [
            'list' => new GetCollection(security: "is_granted('ROLE_USER')"),
            'genid' => new NotExposed(),
        ]);

        self::assertCount(1, $factory->create('App\ApiResource\Fake\Thing'));
    }

    public function testANotExposedOperationRoutedToAnotherControllerStillNeedsARule(): void
    {
        $factory = $this->factoryReturning('App\ApiResource\Fake\Thing', [
            'sneaky' => new NotExposed(controller: 'App\\Controller\\Anything'),
        ]);

        $this->expectException(MissingSecurityRuleException::class);

        $factory->create('App\ApiResource\Fake\Thing');
    }

    private function chainContainsGuard(object $factory): bool
    {
        for ($depth = 0; $depth < 50; ++$depth) {
            if ($factory instanceof DenyByDefaultResourceMetadataCollectionFactory) {
                return true;
            }
            $reflection = new \ReflectionObject($factory);
            if (!$reflection->hasProperty('decorated')) {
                return false;
            }
            $inner = $reflection->getProperty('decorated')->getValue($factory);
            if (!\is_object($inner)) {
                return false;
            }
            $factory = $inner;
        }

        return false;
    }

    /**
     * @param array<string, HttpOperation> $operations
     */
    private function factoryReturning(string $resourceClass, array $operations): DenyByDefaultResourceMetadataCollectionFactory
    {
        $inner = new class($operations) implements ResourceMetadataCollectionFactoryInterface {
            /**
             * @param array<string, HttpOperation> $operations
             */
            public function __construct(private readonly array $operations)
            {
            }

            public function create(string $resourceClass): ResourceMetadataCollection
            {
                return new ResourceMetadataCollection($resourceClass, [
                    new ApiResource(operations: $this->operations),
                ]);
            }
        };

        return new DenyByDefaultResourceMetadataCollectionFactory($inner);
    }
}
