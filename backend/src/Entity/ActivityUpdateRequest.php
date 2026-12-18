<?php

declare(strict_types=1);

namespace App\Entity;

use App\Entity\Enum\ActivityType;
use App\Entity\Enum\ActivityUpdateKind;
use App\Entity\Enum\RequestStatus;
use App\Repository\ActivityUpdateRequestRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Demande de mise à jour à valider par un GE, par évènement (PROP-14) : nouveaux champs
 * publics (`content`) ou co-animateur ajouté après placement (`host_added`).
 */
#[ORM\Entity(repositoryClass: ActivityUpdateRequestRepository::class)]
#[ORM\Table(name: 'activity_update_request')]
#[ORM\UniqueConstraint(name: 'uniq_activity_update_open_content', columns: ['activity_id', 'event_id'], options: ['where' => '(((status)::text = \'open\'::text) AND ((kind)::text = \'content\'::text))'])]
#[ORM\UniqueConstraint(name: 'uniq_activity_update_open_host', columns: ['activity_id', 'event_id', 'host_id'], options: ['where' => '(((status)::text = \'open\'::text) AND ((kind)::text = \'host_added\'::text))'])]
class ActivityUpdateRequest
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    public private(set) Uuid $id;

    #[ORM\Column(length: 120, nullable: true)]
    public ?string $name = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $description = null;

    #[ORM\Column(length: 30, enumType: ActivityType::class, nullable: true)]
    public ?ActivityType $activityType = null;

    #[ORM\Column(length: 500, nullable: true)]
    public ?string $audience = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    public ?User $host = null;

    #[ORM\Column(length: 30, enumType: RequestStatus::class)]
    public RequestStatus $status = RequestStatus::Open;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?User $requestedBy = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?User $decidedBy = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $decidedAt = null;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Activity $activity,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Event $event,
        #[ORM\Column(length: 30, enumType: ActivityUpdateKind::class)]
        public ActivityUpdateKind $kind,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public \DateTimeImmutable $createdAt,
    ) {
        $this->id = Uuid::v7();
    }
}
