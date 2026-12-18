<?php

declare(strict_types=1);

namespace App\Tests\Demo;

use App\DataFixtures\DemoAccounts;
use App\Domain\File\FileStorage;
use App\Entity\User;
use App\Security\Demo\DemoReset;
use App\Tests\Security\Tooling\ApiTestCase;
use App\Tests\Security\Tooling\Services;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\ApplicationTester;

/**
 * Base des tests de la démonstration : jeu de données complet, mode démonstration à la demande
 * (variable d'environnement, comme en production), fichiers dans le dossier de test de l'agent.
 */
abstract class DemoTestCase extends ApiTestCase
{
    /** Mode démonstration au démarrage du noyau. */
    protected bool $demo = true;

    protected function setUp(): void
    {
        $_SERVER['APP_DEMO'] = $_ENV['APP_DEMO'] = $this->demo ? '1' : '0';
        parent::setUp();
    }

    protected function tearDown(): void
    {
        $_SERVER['APP_DEMO'] = $_ENV['APP_DEMO'] = '0';
        parent::tearDown();
    }

    /** Redémarre l'application dans l'autre mode, sur la même base. */
    protected function restart(bool $demo): void
    {
        self::ensureKernelShutdown();
        $this->demo = $demo;
        $this->setUp();
    }

    /**
     * @param array<string, bool|string> $options
     */
    protected function execute(string $name, array $options = []): ApplicationTester
    {
        $this->assertStorageIsIsolated();
        $application = new Application($this->api->client->getKernel());
        $application->setAutoExit(false);
        $tester = new ApplicationTester($application);
        $tester->run(['command' => $name, '--no-interaction' => true] + $options);

        return $tester;
    }

    /** Charge tout le jeu d'exemple, comme `make fixtures`, à la date de l'horloge des tests. */
    protected function loadExampleData(string $referenceDate = '2027-03-20'): void
    {
        $tester = $this->execute('doctrine:fixtures:load', ['--append' => true, '--reference-date' => $referenceDate]);
        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $this->api->em()->clear();
    }

    protected function resetDemo(): void
    {
        $tester = $this->execute('app:demo:reset');
        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $this->api->em()->clear();
    }

    protected function account(string $role): User
    {
        $user = $this->api->em()->getRepository(User::class)->findOneBy(['email' => DemoAccounts::email($role)]);
        self::assertInstanceOf(User::class, $user);

        return $user;
    }

    /**
     * Identifiant du premier élément de la dernière collection dont `$field` vaut `$value`.
     */
    protected function memberId(string $field, string $value): string
    {
        $row = array_find($this->api->members(), static fn (array $member): bool => $value === ($member[$field] ?? null));
        self::assertNotNull($row, $field.' = '.$value);
        self::assertIsString($row['id']);

        return $row['id'];
    }

    /**
     * La réinitialisation efface les fichiers du stockage qu'on lui a **réellement** injecté : on lit
     * donc celui de `DemoReset`, et on s'arrête s'il n'est pas le dossier de test de l'agent. Sans cela,
     * un défaut d'isolation viderait `var/storage`, commun à tout l'arbre de travail.
     */
    private function assertStorageIsIsolated(): void
    {
        $reset = Services::get(static::getContainer(), DemoReset::class);
        $storage = new \ReflectionProperty(DemoReset::class, 'storage')->getValue($reset);
        self::assertInstanceOf(FileStorage::class, $storage);
        self::assertStringStartsWith(self::storageDirectory().'/', $storage->path(str_repeat('0', 40)), 'Stockage non isolé : arrêt avant toute suppression.');
    }
}
