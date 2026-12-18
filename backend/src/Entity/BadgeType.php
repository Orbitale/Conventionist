<?php

declare(strict_types=1);

namespace App\Entity;

use App\Entity\Enum\BadgeFormat;
use App\Entity\Enum\BadgeKind;
use App\Repository\BadgeTypeRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Type de badge d'un évènement (BADGE-01) avec son modèle (format, logo, variante). Les types
 * `volunteer` et `host` sont fournis, uniques par évènement et alimentés automatiquement
 * (BADGE-02).
 */
#[ORM\Entity(repositoryClass: BadgeTypeRepository::class)]
#[ORM\Table(name: 'badge_type')]
#[ORM\UniqueConstraint(name: 'uniq_badge_type_provided', columns: ['event_id', 'kind'], options: ['where' => '((kind)::text <> \'custom\'::text)'])]
class BadgeType
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    public private(set) Uuid $id;

    /** Verrou optimiste (FS RT-04). */
    #[ORM\Version]
    #[ORM\Column(type: Types::INTEGER, options: ['default' => 1])]
    public private(set) int $version = 1;

    #[ORM\Column(length: 30, enumType: BadgeKind::class)]
    public BadgeKind $kind = BadgeKind::Custom;

    #[ORM\Column(length: 30, enumType: BadgeFormat::class)]
    public BadgeFormat $format = BadgeFormat::Card86x54;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?StoredFile $logo = null;

    #[ORM\Column(options: ['default' => 0])]
    public int $position = 0;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Event $event,
        #[ORM\Column(length: 120)]
        public string $name,
        #[ORM\Column(length: 40)]
        public string $printedLabel,
        #[ORM\Column(length: 7)]
        public string $color,
    ) {
        $this->id = Uuid::v7();
    }
}
