<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\ProposalSuggestionRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Suggestion indicative (PROP-08) : un créneau proposable existant, ou une plage libre avec
 * emplacement souhaité facultatif.
 */
#[ORM\Entity(repositoryClass: ProposalSuggestionRepository::class)]
#[ORM\Table(name: 'proposal_suggestion')]
class ProposalSuggestion
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    public private(set) Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    public ?TimeSlot $timeSlot = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $startsAt = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $endsAt = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?Location $preferredLocation = null;

    #[ORM\Column(options: ['default' => 0], columnDefinition: 'INT DEFAULT 0 NOT NULL CHECK (time_slot_id IS NOT NULL OR (starts_at IS NOT NULL AND ends_at IS NOT NULL AND ends_at > starts_at))')]
    public int $position = 0;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Proposal $proposal,
    ) {
        $this->id = Uuid::v7();
    }
}
