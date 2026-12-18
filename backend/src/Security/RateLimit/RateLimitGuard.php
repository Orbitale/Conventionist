<?php

declare(strict_types=1);

namespace App\Security\RateLimit;

use App\Entity\User;
use App\Security\Http\ApiProblemException;
use App\Security\Http\ClientAddress;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\RateLimiter\RateLimit;

/**
 * Limitation de débit (SEC-09) : point d'entrée unique des chantiers.
 *
 *     $this->rateLimit->consume('public_form_ip', $this->rateLimit->clientKey());
 *     $this->rateLimit->consume('pdf_account', $this->rateLimit->accountKey($user));
 *
 * Un dépassement lève une erreur 429 `rate_limited`, message neutre, avec `Retry-After`.
 */
final readonly class RateLimitGuard
{
    public function __construct(private RateLimiterRegistry $registry, private ClientAddress $clientAddress, private ClockInterface $clock)
    {
    }

    /**
     * Consomme un essai ; lève 429 si la limite est atteinte.
     */
    public function consume(string $limiter, string $key, int $tokens = 1): void
    {
        $limit = $this->registry->get($limiter)->create($key)->consume($tokens);
        if (!$limit->isAccepted()) {
            throw $this->tooManyRequests($limit);
        }
    }

    /**
     * Lève 429 si la limite est déjà atteinte, sans consommer d'essai (limites ne comptant que les
     * échecs : connexion, jetons invalides).
     */
    public function ensureAvailable(string $limiter, string $key): void
    {
        $limit = $this->registry->get($limiter)->create($key)->consume(0);
        if (0 === $limit->getRemainingTokens() && $limit->getLimit() > 0) {
            throw $this->tooManyRequests($limit);
        }
    }

    /**
     * Consomme un essai sans jamais lever : renvoie faux si la limite est dépassée.
     */
    public function tryConsume(string $limiter, string $key): bool
    {
        return $this->registry->get($limiter)->create($key)->consume()->isAccepted();
    }

    public function reset(string $limiter, string $key): void
    {
        $this->registry->get($limiter)->create($key)->reset();
    }

    /**
     * Clé par adresse cliente (IPv6 : préfixe /64).
     */
    public function clientKey(): string
    {
        return $this->clientAddress->key();
    }

    public function accountKey(User $user): string
    {
        return $user->getId()->toRfc4122();
    }

    private function tooManyRequests(RateLimit $limit): ApiProblemException
    {
        return ApiProblemException::tooManyRequests($limit->getRetryAfter()->getTimestamp() - $this->clock->now()->getTimestamp());
    }
}
