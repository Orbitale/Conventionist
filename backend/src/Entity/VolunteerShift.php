<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\VolunteerShiftRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Créneau bénévole (BENO-R2, BENO-R3) : horaires libres, lien indicatif facultatif vers une
 * séance. La capacité est garantie en transaction avec verrou sur le créneau (SEC-14).
 */
#[ORM\Entity(repositoryClass: VolunteerShiftRepository::class)]
#[ORM\Table(name: 'volunteer_shift')]
#[ORM\Index(name: 'idx_volunteer_shift_event_starts_at', columns: ['event_id', 'starts_at'])]
#[ORM\Index(name: 'idx_volunteer_shift_post', columns: ['post_id'])]
#[ORM\Index(name: 'idx_volunteer_shift_session', columns: ['session_id'])]
class VolunteerShift
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    public private(set) Uuid $id;

    /** Verrou optimiste (FS RT-04). */
    #[ORM\Version]
    #[ORM\Column(type: Types::INTEGER, options: ['default' => 1])]
    public private(set) int $version = 1;

    #[ORM\Column(options: ['default' => 1], columnDefinition: 'INT DEFAULT 1 NOT NULL CHECK (min_volunteers >= 0)')]
    public int $minVolunteers = 1;

    /** NULL = pas de plafond. */
    #[ORM\Column(nullable: true, columnDefinition: 'INT DEFAULT NULL CHECK (max_volunteers IS NULL OR max_volunteers >= min_volunteers)')]
    public ?int $maxVolunteers = null;

    #[ORM\Column(options: ['default' => false])]
    public bool $selfService = false;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?Session $session = null;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false)]
        public VolunteerPost $post,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Event $event,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public \DateTimeImmutable $startsAt,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, columnDefinition: 'TIMESTAMP(0) WITH TIME ZONE NOT NULL CHECK (ends_at > starts_at)')]
        public \DateTimeImmutable $endsAt,
    ) {
        $this->id = Uuid::v7();
    }
}
