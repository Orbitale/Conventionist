<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\EventManagerRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Gestionnaire d'un évènement (GE).
 */
#[ORM\Entity(repositoryClass: EventManagerRepository::class)]
#[ORM\Table(name: 'event_manager')]
#[ORM\UniqueConstraint(name: 'uniq_event_manager_event_user', columns: ['event_id', 'user_id'])]
class EventManager
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    public private(set) Uuid $id;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Event $event,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public User $user,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public \DateTimeImmutable $addedAt,
    ) {
        $this->id = Uuid::v7();
    }
}
