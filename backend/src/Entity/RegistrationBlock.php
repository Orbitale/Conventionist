<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\RegistrationBlockRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Compte ou adresse bloqué pour les inscriptions d'un évènement (INS-12).
 */
#[ORM\Entity(repositoryClass: RegistrationBlockRepository::class)]
#[ORM\Table(name: 'registration_block')]
#[ORM\UniqueConstraint(name: 'uniq_registration_block_event_user', columns: ['event_id', 'user_id'])]
#[ORM\UniqueConstraint(name: 'uniq_registration_block_event_email_canonical', columns: ['event_id', 'email_canonical'])]
class RegistrationBlock
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    public private(set) Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    public ?User $user = null;

    #[ORM\Column(length: 254, nullable: true, columnDefinition: 'VARCHAR(254) DEFAULT NULL CHECK ((user_id IS NULL) <> (email_canonical IS NULL))')]
    public ?string $emailCanonical = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?User $createdBy = null;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Event $event,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public \DateTimeImmutable $createdAt,
    ) {
        $this->id = Uuid::v7();
    }
}
