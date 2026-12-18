<?php

declare(strict_types=1);

namespace App\Entity;

use App\Entity\Enum\EventStatus;
use App\Repository\EventRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Évènement (FS §4.5). `slug` n'est réservé qu'à la publication (index unique partiel,
 * SEC-25). Les instants sont stockés en UTC ; `timezone` sert à l'affichage et à la saisie
 * (RT-01).
 */
#[ORM\Entity(repositoryClass: EventRepository::class)]
#[ORM\Table(name: 'event')]
#[ORM\UniqueConstraint(name: 'uniq_event_published_slug', columns: ['slug'], options: ['where' => '((status)::text = \'published\'::text)'])]
#[ORM\Index(name: 'idx_event_venue', columns: ['venue_id'])]
#[ORM\Index(name: 'idx_event_status_starts_at', columns: ['status', 'starts_at'])]
class Event
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    public private(set) Uuid $id;

    /** Verrou optimiste (FS RT-04). */
    #[ORM\Version]
    #[ORM\Column(type: Types::INTEGER, options: ['default' => 1])]
    public private(set) int $version = 1;

    /** Texte mis en forme, assaini à l'écriture (SEC-08). */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $description = null;

    #[ORM\Column(length: 30, enumType: EventStatus::class)]
    public EventStatus $status = EventStatus::Draft;

    /** Publication du programme, séparée de celle de l'évènement (EVT-14). */
    #[ORM\Column(options: ['default' => false])]
    public bool $schedulePublished = false;

    #[ORM\Column(length: 500, nullable: true)]
    public ?string $ticketingUrl = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?StoredFile $cover = null;

    /** E-mail de contact public (EVT-04). */
    #[ORM\Column(length: 254, nullable: true)]
    public ?string $contactEmail = null;

    #[ORM\Column(options: ['default' => false])]
    public bool $proposalsOpen = false;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $proposalsDeadline = null;

    #[ORM\Column(options: ['default' => false])]
    public bool $registrationsOpen = false;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $registrationsOpenAt = null;

    #[ORM\Column(options: ['default' => false])]
    public bool $volunteerApplicationsOpen = false;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $volunteerApplicationsDeadline = null;

    /** EVT-05, PROP-10. */
    #[ORM\Column(options: ['default' => true])]
    public bool $hostsManageRegistrations = true;

    #[ORM\Column(options: ['default' => false])]
    public bool $accountRequiredForRegistration = false;

    /** Plafond de places simultanées par personne ; NULL = taille maximale de groupe (INS-11). */
    #[ORM\Column(nullable: true, columnDefinition: 'INT DEFAULT NULL CHECK (max_concurrent_seats IS NULL OR max_concurrent_seats >= 1)')]
    public ?int $maxConcurrentSeats = null;

    /** EVT-13. */
    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $anonymizedAt = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $anonymizationNoticeSentAt = null;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false)]
        public Venue $venue,
        #[ORM\Column(length: 120)]
        public string $name,
        #[ORM\Column(length: 120)]
        public string $slug,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public \DateTimeImmutable $startsAt,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, columnDefinition: 'TIMESTAMP(0) WITH TIME ZONE NOT NULL CHECK (ends_at > starts_at)')]
        public \DateTimeImmutable $endsAt,
        #[ORM\Column(length: 64)]
        public string $timezone,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public \DateTimeImmutable $createdAt,
    ) {
        $this->id = Uuid::v7();
    }
}
