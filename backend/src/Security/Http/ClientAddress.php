<?php

declare(strict_types=1);

namespace App\Security\Http;

use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Adresse cliente servant de clé aux limites de débit (SEC-09). Elle vient de la requête, donc des
 * seuls mandataires déclarés (`trusted_proxies`). Une adresse IPv6 est réduite à son préfixe /64.
 */
final readonly class ClientAddress
{
    public function __construct(private RequestStack $requests)
    {
    }

    public function raw(): ?string
    {
        return $this->requests->getMainRequest()?->getClientIp();
    }

    public function key(): string
    {
        return self::normalize($this->raw() ?? 'cli');
    }

    public static function normalize(string $ip): string
    {
        if (false === filter_var($ip, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV6)) {
            return $ip;
        }

        $packed = inet_pton($ip);
        if (false === $packed) {
            return $ip;
        }

        return inet_ntop(substr($packed, 0, 8).str_repeat("\0", 8)).'/64';
    }
}
