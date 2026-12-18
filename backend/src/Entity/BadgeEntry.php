<?php

declare(strict_types=1);

namespace App\Entity;

use App\Entity\Enum\BadgeEntrySource;
use App\Repository\BadgeEntryRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Entrée de badge persistante (BADGE-02, BADGE-03). Une entrée automatique est identifiée par
 * (type, bénévole), (type, compte animateur) ou (type, activité de l'organisation) pour un
 * animateur en texte libre.
 */
#[ORM\Entity(repositoryClass: BadgeEntryRepository::class)]
#[ORM\Table(name: 'badge_entry')]
#[ORM\UniqueConstraint(name: 'uniq_badge_entry_badge_type_volunteer', columns: ['badge_type_id', 'volunteer_id'])]
#[ORM\UniqueConstraint(name: 'uniq_badge_entry_badge_type_host_user', columns: ['badge_type_id', 'host_user_id'])]
#[ORM\UniqueConstraint(name: 'uniq_badge_entry_badge_type_host_activity', columns: ['badge_type_id', 'host_activity_id'])]
class BadgeEntry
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
    public ?Volunteer $volunteer = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?User $hostUser = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?Activity $hostActivity = null;

    #[ORM\Column(length: 120, nullable: true)]
    public ?string $secondaryLine = null;

    #[ORM\Column(options: ['default' => false])]
    public bool $toRemove = false;

    #[ORM\Column(options: ['default' => false])]
    public bool $toVerify = false;

    /** Exploitée par l'interface en R2 (BADGE-07). */
    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $lastGeneratedAt = null;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public BadgeType $badgeType,
        #[ORM\Column(length: 30, enumType: BadgeEntrySource::class)]
        public BadgeEntrySource $source,
        #[ORM\Column(length: 120)]
        public string $name,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public \DateTimeImmutable $createdAt,
    ) {
        $this->id = Uuid::v7();
    }
}
