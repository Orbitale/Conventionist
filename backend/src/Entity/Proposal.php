<?php

declare(strict_types=1);

namespace App\Entity;

use App\Entity\Enum\ProposalStatus;
use App\Repository\ProposalRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Proposition d'une activité à un évènement (machine à états de FS §4.7). Une seule
 * proposition non retirée par activité et par évènement.
 */
#[ORM\Entity(repositoryClass: ProposalRepository::class)]
#[ORM\Table(name: 'proposal')]
#[ORM\UniqueConstraint(name: 'uniq_proposal_active', columns: ['activity_id', 'event_id'], options: ['where' => '((status)::text <> \'withdrawn\'::text)'])]
#[ORM\Index(name: 'idx_proposal_event_status', columns: ['event_id', 'status'])]
class Proposal
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    public private(set) Uuid $id;

    /** Verrou optimiste (FS RT-04). */
    #[ORM\Version]
    #[ORM\Column(type: Types::INTEGER, options: ['default' => 1])]
    public private(set) int $version = 1;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?User $submittedBy = null;

    #[ORM\Column(length: 30, enumType: ProposalStatus::class)]
    public ProposalStatus $status = ProposalStatus::Submitted;

    #[ORM\Column(options: ['default' => 1], columnDefinition: 'INT DEFAULT 1 NOT NULL CHECK (desired_session_count >= 1)')]
    public int $desiredSessionCount = 1;

    /** Message aux organisateurs. */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $message = null;

    /** Message de l'organisation (décision). */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $organizerMessage = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $decidedAt = null;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false)]
        public Activity $activity,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Event $event,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public \DateTimeImmutable $createdAt,
    ) {
        $this->id = Uuid::v7();
    }
}
