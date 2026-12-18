<?php

declare(strict_types=1);

namespace App\Tests\Instance;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/** Dossier des fichiers envoyés : `var/storage`, sauf si `APP_STORAGE_DIR` en choisit un autre. */
final class StorageDirectoryTest extends KernelTestCase
{
    private const string VARIABLE = 'APP_STORAGE_DIR';

    protected function tearDown(): void
    {
        unset($_SERVER[self::VARIABLE], $_ENV[self::VARIABLE]);
        parent::tearDown();
    }

    public function testDefaultsToTheProjectFolder(): void
    {
        $container = self::getContainer();

        self::assertSame($container->getParameter('kernel.project_dir').'/var/storage', $container->getParameter('app.storage_dir'));
    }

    public function testCanBeMovedByTheEnvironment(): void
    {
        $_SERVER[self::VARIABLE] = $_ENV[self::VARIABLE] = '/srv/conventionist/fichiers';

        self::assertSame('/srv/conventionist/fichiers', self::getContainer()->getParameter('app.storage_dir'));
    }
}
