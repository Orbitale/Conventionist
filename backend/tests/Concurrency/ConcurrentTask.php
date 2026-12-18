<?php

declare(strict_types=1);

namespace App\Tests\Concurrency;

use Psr\Container\ContainerInterface;

/**
 * Travail exécuté dans un **processus séparé**, en même temps que d'autres (voir
 * `ConcurrencyTestCase::race()`). La classe n'a pas de constructeur ; les services se prennent dans
 * le conteneur de test (services privés compris).
 */
interface ConcurrentTask
{
    /**
     * @param array<string, scalar|null> $arguments valeurs simples passées par le test (identifiants…)
     *
     * @return array<string, scalar|null> résultat rendu au test ; une `ApiProblemException` levée
     *                                    est rendue comme `['refused' => <code du problème>]`
     */
    public function run(ContainerInterface $container, array $arguments): array;
}
