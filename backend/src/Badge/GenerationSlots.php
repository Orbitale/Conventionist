<?php

declare(strict_types=1);

namespace App\Badge;

use App\Domain\Badge\BadgeLimits;
use App\Security\Http\ApiProblemException;
use App\Security\Token\SecretKey;
use Doctrine\DBAL\Connection;
use Symfony\Component\Lock\LockFactory;

/**
 * Deux générations simultanées par instance (SEC-16) : la troisième est refusée tout de suite
 * (409 `generation_busy`), sans attendre. La clé porte une empreinte de l'instance : deux instances
 * sur la même machine ne partagent pas leurs places.
 */
final readonly class GenerationSlots
{
    public function __construct(private LockFactory $locks, private Connection $connection, private SecretKey $secret)
    {
    }

    /**
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public function run(callable $work): mixed
    {
        for ($slot = 1; $slot <= BadgeLimits::SIMULTANEOUS_GENERATIONS; ++$slot) {
            $lock = $this->locks->createLock($this->key($slot), BadgeLimits::GENERATION_SECONDS * 2);
            if (!$lock->acquire()) {
                continue;
            }
            try {
                return $work();
            } finally {
                $lock->release();
            }
        }

        throw ApiProblemException::conflict('generation_busy', 'Deux générations sont déjà en cours : réessayez dans un instant.', ['limit' => BadgeLimits::SIMULTANEOUS_GENERATIONS]);
    }

    public function key(int $slot): string
    {
        return \sprintf('badge-pdf-%s-%d', substr($this->secret->fingerprint('badge-generation', (string) $this->connection->getDatabase()), 0, 32), $slot);
    }
}
