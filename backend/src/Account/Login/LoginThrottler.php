<?php

declare(strict_types=1);

namespace App\Account\Login;

use App\Security\Token\SecretKey;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Délai progressif de connexion par compte (SEC-09) : après quelques échecs consécutifs, chaque
 * nouvel essai doit attendre — 1 s, 2 s, 4 s… plafonné à 30 s — **jamais de blocage**. Le compteur
 * est tenu par empreinte de l'adresse saisie, que le compte existe ou non.
 */
final readonly class LoginThrottler
{
    /** Nombre d'échecs tolérés sans délai. */
    public const int FREE_FAILURES = 3;
    public const int MAX_DELAY_SECONDS = 30;

    public function __construct(private EntityManagerInterface $em, private ClockInterface $clock, private SecretKey $secretKey)
    {
    }

    /**
     * @return int secondes restant à attendre avant le prochain essai (0 = essai permis)
     */
    public function remainingDelay(string $identifier): int
    {
        $row = $this->em->getConnection()->fetchAssociative('SELECT failures, last_failure_at FROM login_throttle WHERE key_hash = :key', ['key' => $this->key($identifier)]);
        if (false === $row || !\is_string($row['last_failure_at']) || !is_numeric($row['failures'])) {
            return 0;
        }

        $readyAt = new \DateTimeImmutable($row['last_failure_at'])->getTimestamp() + self::delayAfter((int) $row['failures']);

        return max(0, $readyAt - $this->clock->now()->getTimestamp());
    }

    public function recordFailure(string $identifier): void
    {
        $now = $this->clock->now()->format('Y-m-d H:i:s');
        $this->em->getConnection()->executeStatement(
            'INSERT INTO login_throttle (key_hash, failures, last_failure_at) VALUES (:key, 1, :now)
             ON CONFLICT (key_hash) DO UPDATE SET failures = login_throttle.failures + 1, last_failure_at = EXCLUDED.last_failure_at',
            ['key' => $this->key($identifier), 'now' => $now],
        );
    }

    public function reset(string $identifier): void
    {
        $this->em->getConnection()->delete('login_throttle', ['key_hash' => $this->key($identifier)]);
    }

    public function purgeOlderThan(\DateTimeImmutable $limit): void
    {
        $this->em->getConnection()->executeStatement('DELETE FROM login_throttle WHERE last_failure_at < :limit', ['limit' => $limit->format('Y-m-d H:i:s')]);
    }

    public static function delayAfter(int $failures): int
    {
        if ($failures < self::FREE_FAILURES) {
            return 0;
        }

        return min(self::MAX_DELAY_SECONDS, 2 ** min(10, $failures - self::FREE_FAILURES));
    }

    private function key(string $identifier): string
    {
        return $this->secretKey->fingerprint('login-throttle', $identifier);
    }
}
