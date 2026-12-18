<?php

declare(strict_types=1);

namespace App\Entity;

use App\Entity\Enum\RequestStatus;
use App\Repository\SessionCancellationRequestRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Demande d'annulation d'une séance par un animateur (PROP-13).
 */
#[ORM\Entity(repositoryClass: SessionCancellationRequestRepository::class)]
#[ORM\Table(name: 'session_cancellation_request')]
#[ORM\UniqueConstraint(name: 'uniq_session_cancellation_open', columns: ['session_id'], options: ['where' => '((status)::text = \'open\'::text)'])]
class SessionCancellationRequest
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    public private(set) Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?User $requestedBy = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $reason = null;

    #[ORM\Column(length: 30, enumType: RequestStatus::class)]
    public RequestStatus $status = RequestStatus::Open;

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
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public \DateTimeImmutable $createdAt,
    ) {
        $this->id = Uuid::v7();
    }
}
