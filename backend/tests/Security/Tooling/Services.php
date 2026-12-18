<?php

declare(strict_types=1);

namespace App\Tests\Security\Tooling;

use Psr\Container\ContainerInterface;

/**
 * Accès typé aux services dans les tests (conteneur de test : services privés compris).
 *
 *     $tokens = Services::get(static::getContainer(), AccountTokenManager::class);
 */
final class Services
{
    /**
     * @template T of object
     *
     * @param class-string<T> $class classe attendue
     * @param string|null     $id    identifiant du service s'il diffère de la classe
     *
     * @return T
     */
    public static function get(ContainerInterface $container, string $class, ?string $id = null): object
    {
        $name = $id ?? $class;
        $service = $container->get($name);
        if (!$service instanceof $class) {
            throw new \LogicException(\sprintf('Le service « %s » n\'est pas un %s.', $name, $class));
        }

        return $service;
    }
}
