<?php

declare(strict_types=1);

namespace App\Tests\Security\Tooling;

use App\Security\RateLimit\RateLimiterRegistry;
use Psr\Container\ContainerInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Component\Yaml\Yaml;

require_once __DIR__.'/rate_limiter_clock.php';

/**
 * Réactive, pour un test, des limiteurs de débit avec leurs valeurs **de production** : celles de
 * `config/packages/rate_limiter.yaml`, relues ici pour qu'il n'y ait qu'une seule source (SEC-09).
 * En environnement de test tous les limiteurs sont « sans limite » par défaut.
 *
 *     RateLimits::enable(static::getContainer(), 'public_form_ip');
 *     // … atteindre la limite (429), puis :
 *     static::mockTime('+1 hour');   // la limite est rétablie
 *
 * L'état des limiteurs activés est en mémoire : il disparaît avec le noyau du test.
 */
final class RateLimits
{
    public static function enable(ContainerInterface $container, string ...$names): void
    {
        self::enableWith($container, array_values($names));
    }

    /**
     * @param list<string>       $names
     * @param array<string, int> $limits plafonds forcés (ex. `unverified_email_instance`, réglable par env)
     */
    public static function enableWith(ContainerInterface $container, array $names, array $limits = []): void
    {
        $registry = Services::get($container, RateLimiterRegistry::class);
        $config = self::productionConfig();

        foreach ($names as $name) {
            $limiter = $config[$name] ?? throw new \InvalidArgumentException(\sprintf('Limiteur « %s » absent de rate_limiter.yaml.', $name));
            $limit = $limits[$name] ?? $limiter['limit'];
            if (!\is_int($limit)) {
                // Plafond lu dans l'environnement (%env(int:…)%) : valeur de .env, sauf plafond forcé.
                $env = 1 === preg_match('/%env\(int:(\w+)\)%/', $limit, $m) ? ($_SERVER[$m[1]] ?? $_ENV[$m[1]] ?? null) : $limit;
                $limit = is_numeric($env) ? (int) $env : 500;
            }
            $registry->replace($name, new RateLimiterFactory(
                ['id' => $name, 'policy' => $limiter['policy'], 'limit' => $limit, 'interval' => $limiter['interval']],
                new InMemoryStorage(),
            ));
        }
    }

    /**
     * Plafond de production d'un limiteur (pour écrire « N essais passent, le N+1ᵉ est refusé »).
     */
    public static function limit(string $name): int
    {
        $limit = self::productionConfig()[$name]['limit'] ?? null;
        if (!\is_int($limit)) {
            throw new \InvalidArgumentException(\sprintf('Le limiteur « %s » n\'a pas de plafond fixe.', $name));
        }

        return $limit;
    }

    /**
     * @return array<string, array{policy: string, limit: int|string, interval: string}>
     */
    private static function productionConfig(): array
    {
        $yaml = Yaml::parseFile(\dirname(__DIR__, 3).'/config/packages/rate_limiter.yaml');
        $framework = \is_array($yaml) ? ($yaml['framework'] ?? null) : null;
        /** @var array<string, array{policy: string, limit: int|string, interval: string}> $config */
        $config = \is_array($framework) ? (array) ($framework['rate_limiter'] ?? []) : [];

        return $config;
    }
}
