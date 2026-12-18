<?php

declare(strict_types=1);

namespace App\Entity;

use App\Entity\Enum\RequestStatus;
use App\Repository\VolunteerRequestRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Demande de bénévoles d'un animateur pour sa séance (PROP-11, BENO-11).
 */
#[ORM\Entity(repositoryClass: VolunteerRequestRepository::class)]
#[ORM\Table(name: 'volunteer_request')]
#[ORM\Index(name: 'idx_volunteer_request_session_status', columns: ['session_id', 'status'])]
class VolunteerRequest
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    public private(set) Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?User $requestedBy = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $instructions = null;

    #[ORM\Column(length: 30, enumType: RequestStatus::class)]
    public RequestStatus $status = RequestStatus::Open;

    /** Créneau créé en réponse. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?VolunteerShift $shift = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $decisionMessage = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?User $decidedBy = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $decidedAt = null;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Session $session,
        #[ORM\Column(columnDefinition: 'INT NOT NULL CHECK (requested_count >= 1)')]
        public int $requestedCount,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public \DateTimeImmutable $createdAt,
    ) {
        $this->id = Uuid::v7();
    }
}
