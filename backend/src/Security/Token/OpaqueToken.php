<?php

declare(strict_types=1);

namespace App\Security\Token;

/**
 * Jetons opaques de 256 bits aléatoires, dont seule l'empreinte est stockée (SEC-04, SEC-11,
 * SEC-17). L'entropie du jeton rend inutile un hachage lent : SHA-256 suffit.
 */
final class OpaqueToken
{
    public static function generate(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    public static function hash(#[\SensitiveParameter] string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * Un jeton bien formé : 43 caractères base64url (rejet immédiat du reste, sans requête).
     */
    public static function isWellFormed(string $token): bool
    {
        return 1 === preg_match('/^[A-Za-z0-9_-]{43}$/', $token);
    }
}
