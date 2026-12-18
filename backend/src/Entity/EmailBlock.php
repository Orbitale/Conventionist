<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Adresse ne voulant plus recevoir d'e-mail de cette instance (SEC-29) : seule l'empreinte de
 * l'adresse canonique est conservée.
 */
#[ORM\Entity]
#[ORM\Table(name: 'email_block')]
class EmailBlock
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(length: 64)]
        private string $emailHash,
        #[ORM\Column]
        private \DateTimeImmutable $createdAt,
    ) {
    }

    public function getEmailHash(): string
    {
        return $this->emailHash;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
