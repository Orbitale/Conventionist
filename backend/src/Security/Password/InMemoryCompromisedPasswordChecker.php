<?php

declare(strict_types=1);

namespace App\Security\Password;

use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;
use Symfony\Component\DependencyInjection\Attribute\When;

/**
 * Environnement de test seulement : aucun appel réseau. Un test déclare les mots de passe
 * « compromis » ou simule la panne du service. (`HibpCompromisedPasswordChecker` est testé à part
 * avec un client HTTP simulé.).
 */
#[When(env: 'test')]
#[AsAlias(CompromisedPasswordChecker::class, public: true)]
#[Autoconfigure(public: true)]
final class InMemoryCompromisedPasswordChecker implements CompromisedPasswordChecker
{
    /** @var list<string> */
    public static array $compromised = [];
    public static bool $unavailable = false;

    public function isCompromised(#[\SensitiveParameter] string $password): ?bool
    {
        if (self::$unavailable) {
            return null;
        }

        return \in_array($password, self::$compromised, true);
    }

    public static function resetState(): void
    {
        self::$compromised = [];
        self::$unavailable = false;
    }
}
