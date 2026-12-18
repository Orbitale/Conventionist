<?php

/**
 * Le composant RateLimiter de Symfony lit l'heure par `microtime(true)` : ces fonctions, déclarées
 * dans ses espaces de noms, lui font suivre l'horloge fixée des tests (`Clock::get()`), pour
 * atteindre une limite puis la voir rétablie sans attendre.
 */

declare(strict_types=1);

namespace Symfony\Component\RateLimiter\Policy {
    use Symfony\Component\Clock\Clock;

    function microtime(bool $asFloat = false): string|float
    {
        $now = (float) Clock::get()->now()->format('U.u');

        return $asFloat ? $now : \sprintf('%.8F %d', $now - floor($now), (int) $now);
    }
}

namespace Symfony\Component\RateLimiter\Storage {
    use Symfony\Component\Clock\Clock;

    function microtime(bool $asFloat = false): string|float
    {
        $now = (float) Clock::get()->now()->format('U.u');

        return $asFloat ? $now : \sprintf('%.8F %d', $now - floor($now), (int) $now);
    }
}
