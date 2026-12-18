<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\TimeSlotRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Créneau du programme (FS §4.6) : période sur un emplacement. Le non-chevauchement (PROG-R2)
 * est garanti en transaction avec verrou sur l'évènement (SEC-14).
 */
#[ORM\Entity(repositoryClass: TimeSlotRepository::class)]
#[ORM\Table(name: 'time_slot')]
#[ORM\Index(name: 'idx_time_slot_event_starts_at_ends_at', columns: ['event_id', 'starts_at', 'ends_at'])]
#[ORM\Index(name: 'idx_time_slot_location', columns: ['location_id'])]
class TimeSlot
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    public private(set) Uuid $id;

    /** Verrou optimiste (FS RT-04). */
    #[ORM\Version]
    #[ORM\Column(type: Types::INTEGER, options: ['default' => 1])]
    public private(set) int $version = 1;

    /** « Occupe tout l'emplacement » (PROG-R2). */
    #[ORM\Column(options: ['default' => true])]
    public bool $exclusive = true;

    #[ORM\Column(options: ['default' => false])]
    public bool $proposable = false;

    /** Matériel disponible. */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $equipment = null;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Event $event,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false)]
        public Location $location,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public \DateTimeImmutable $startsAt,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, columnDefinition: 'TIMESTAMP(0) WITH TIME ZONE NOT NULL CHECK (ends_at > starts_at)')]
        public \DateTimeImmutable $endsAt,
    ) {
        $this->id = Uuid::v7();
    }
}
