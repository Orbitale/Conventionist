<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Délai progressif de connexion par compte (SEC-09) : compteur d'échecs consécutifs par empreinte
 * d'adresse e-mail saisie — que le compte existe ou non, pour ne rien révéler. Jamais de blocage :
 * seulement un délai plafonné à 30 s.
 */
#[ORM\Entity]
#[ORM\Table(name: 'login_throttle')]
class LoginThrottle
{
    #[ORM\Column]
    private int $failures = 0;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column(length: 64)]
        private string $keyHash,
        #[ORM\Column]
        private \DateTimeImmutable $lastFailureAt,
    ) {
    }

    public function getKeyHash(): string
    {
        return $this->keyHash;
    }

    public function getFailures(): int
    {
        return $this->failures;
    }

    public function getLastFailureAt(): \DateTimeImmutable
    {
        return $this->lastFailureAt;
    }

    public function recordFailure(\DateTimeImmutable $at): void
    {
        ++$this->failures;
        $this->lastFailureAt = $at;
    }
}
