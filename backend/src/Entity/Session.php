<?php

declare(strict_types=1);

namespace App\Entity;

use App\Entity\Enum\ActivityType;
use App\Entity\Enum\SessionAccess;
use App\Entity\Enum\SessionStatus;
use App\Repository\SessionRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Séance (PROG-R5) : objet propre, distinct du créneau. Porte la copie figée des champs
 * publics de l'activité (PROG-R6) et une copie de l'horaire et de l'emplacement, tenue à jour
 * tant qu'elle est planifiée et conservée à l'annulation. Une séance planifiée a toujours un
 * créneau ; un créneau porte au plus une séance planifiée (index unique partiel).
 */
#[ORM\Entity(repositoryClass: SessionRepository::class)]
#[ORM\Table(name: 'session')]
#[ORM\UniqueConstraint(name: 'uniq_session_planned_slot', columns: ['time_slot_id'], options: ['where' => '((status)::text = \'planned\'::text)'])]
#[ORM\Index(name: 'idx_session_event_starts_at', columns: ['event_id', 'starts_at'])]
#[ORM\Index(name: 'idx_session_activity', columns: ['activity_id'])]
class Session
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
    public ?TimeSlot $timeSlot = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?Proposal $proposal = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $description = null;

    #[ORM\Column(length: 500, nullable: true)]
    public ?string $audience = null;

    #[ORM\Column(length: 30, enumType: SessionAccess::class)]
    public SessionAccess $access = SessionAccess::Registration;

    #[ORM\Column(options: ['default' => false])]
    public bool $registrationsOpen = false;

    /** Jauge ; NULL = illimitée. */
    #[ORM\Column(nullable: true, columnDefinition: 'INT DEFAULT NULL CHECK (capacity IS NULL OR capacity >= 0)')]
    public ?int $capacity = null;

    #[ORM\Column(options: ['default' => 10], columnDefinition: 'INT DEFAULT 10 NOT NULL CHECK (max_group_size >= 1)')]
    public int $maxGroupSize = 10;

    #[ORM\Column(options: ['default' => true])]
    public bool $visible = true;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $attendeeMessage = null;

    #[ORM\Column(length: 30, enumType: SessionStatus::class, columnDefinition: 'VARCHAR(30) NOT NULL CHECK (status = \'cancelled\' OR time_slot_id IS NOT NULL)')]
    public SessionStatus $status = SessionStatus::Planned;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $cancellationReason = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $cancelledAt = null;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Event $event,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false)]
        public Activity $activity,
        #[ORM\Column(length: 120)]
        public string $title,
        #[ORM\Column(length: 30, enumType: ActivityType::class)]
        public ActivityType $activityType,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public \DateTimeImmutable $startsAt,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, columnDefinition: 'TIMESTAMP(0) WITH TIME ZONE NOT NULL CHECK (ends_at > starts_at)')]
        public \DateTimeImmutable $endsAt,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false)]
        public Location $location,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public \DateTimeImmutable $createdAt,
    ) {
        $this->id = Uuid::v7();
    }
}
