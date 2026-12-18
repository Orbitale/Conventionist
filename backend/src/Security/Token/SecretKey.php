<?php

declare(strict_types=1);

namespace App\Security\Token;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Dérivations du secret de l'application : empreintes à clé (adresses e-mail, pseudonymes) et
 * chiffrement au repos (secret TOTP). Chaque usage a sa propre clé dérivée.
 */
final readonly class SecretKey
{
    public function __construct(
        #[Autowire(env: 'APP_SECRET')]
        #[\SensitiveParameter]
        private string $secret,
    ) {
    }

    /**
     * Empreinte à clé, hexadécimale (64 caractères).
     */
    public function fingerprint(string $usage, string $value): string
    {
        return hash_hmac('sha256', $value, $this->derive($usage));
    }

    public function encrypt(string $usage, #[\SensitiveParameter] string $plain): string
    {
        $nonce = random_bytes(\SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return base64_encode($nonce.sodium_crypto_secretbox($plain, $nonce, $this->derive($usage)));
    }

    public function decrypt(string $usage, string $encrypted): ?string
    {
        $raw = base64_decode($encrypted, true);
        if (false === $raw || \strlen($raw) <= \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return null;
        }

        $plain = sodium_crypto_secretbox_open(
            substr($raw, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($raw, 0, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            $this->derive($usage),
        );

        return false === $plain ? null : $plain;
    }

    /**
     * @return non-empty-string clé de 32 octets
     */
    private function derive(string $usage): string
    {
        return hash_hmac('sha256', 'conventionist:'.$usage, $this->secret, true);
    }
}
