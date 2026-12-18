<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\SessionHostRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Animateur validé d'une séance (copie figée, PROP-14). `user` est NULL pour le nom en texte
 * libre d'une activité de l'organisation.
 */
#[ORM\Entity(repositoryClass: SessionHostRepository::class)]
#[ORM\Table(name: 'session_host')]
#[ORM\UniqueConstraint(name: 'uniq_session_host_session_user', columns: ['session_id', 'user_id'])]
class SessionHost
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    public private(set) Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?User $user = null;

    #[ORM\Column(options: ['default' => 0])]
    public int $position = 0;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Session $session,
        #[ORM\Column(length: 120)]
        public string $displayName,
    ) {
        $this->id = Uuid::v7();
    }
}
