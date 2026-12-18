<?php

declare(strict_types=1);

namespace App\Entity;

use App\Entity\Enum\DigestKind;
use App\Repository\DigestItemRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * File des résumés aux gestionnaires (NOTIF-06) : un élément par fait à signaler, envoyé
 * groupé (1 e-mail par heure et par évènement).
 */
#[ORM\Entity(repositoryClass: DigestItemRepository::class)]
#[ORM\Table(name: 'digest_item')]
#[ORM\Index(name: 'idx_digest_item_event_sent_at', columns: ['event_id', 'sent_at'])]
class DigestItem
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    public private(set) Uuid $id;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $sentAt = null;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Event $event,
        #[ORM\Column(length: 30, enumType: DigestKind::class)]
        public DigestKind $kind,
        #[ORM\Column(type: UuidType::NAME)]
        public Uuid $subjectId,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public \DateTimeImmutable $createdAt,
    ) {
        $this->id = Uuid::v7();
    }
}
