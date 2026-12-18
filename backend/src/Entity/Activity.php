<?php

declare(strict_types=1);

namespace App\Entity;

use App\Entity\Enum\ActivityType;
use App\Repository\ActivityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Activité (FS §4.7). `organizerEvent` et `hostDisplayName` ne sont renseignés que pour une
 * activité de l'organisation (PROG-05), qui n'a pas forcément d'`ActivityHost`.
 */
#[ORM\Entity(repositoryClass: ActivityRepository::class)]
#[ORM\Table(name: 'activity')]
#[ORM\Index(name: 'idx_activity_organizer_event', columns: ['organizer_event_id'])]
class Activity
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    public private(set) Uuid $id;

    /** Verrou optimiste (FS RT-04). */
    #[ORM\Version]
    #[ORM\Column(type: Types::INTEGER, options: ['default' => 1])]
    public private(set) int $version = 1;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $description = null;

    #[ORM\Column(nullable: true, columnDefinition: 'INT DEFAULT NULL CHECK (usual_duration_minutes IS NULL OR usual_duration_minutes > 0)')]
    public ?int $usualDurationMinutes = null;

    #[ORM\Column(nullable: true, columnDefinition: 'INT DEFAULT NULL CHECK (min_participants IS NULL OR min_participants >= 1)')]
    public ?int $minParticipants = null;

    #[ORM\Column(nullable: true, columnDefinition: 'INT DEFAULT NULL CHECK (max_participants IS NULL OR max_participants >= COALESCE(min_participants, 1))')]
    public ?int $maxParticipants = null;

    #[ORM\Column(length: 500, nullable: true)]
    public ?string $audience = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $requiredEquipment = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $specialNeeds = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    public ?Event $organizerEvent = null;

    #[ORM\Column(length: 120, nullable: true)]
    public ?string $hostDisplayName = null;

    /** Faux quand le dernier animateur a supprimé son compte (CPT-06). */
    #[ORM\Column(options: ['default' => true])]
    public bool $proposable = true;

    public function __construct(
        #[ORM\Column(length: 120)]
        public string $name,
        #[ORM\Column(length: 30, enumType: ActivityType::class)]
        public ActivityType $type,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public \DateTimeImmutable $createdAt,
    ) {
        $this->id = Uuid::v7();
    }
}
