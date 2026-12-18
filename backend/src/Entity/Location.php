<?php

declare(strict_types=1);

namespace App\Entity;

use App\Entity\Enum\LocationType;
use App\Repository\LocationRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Emplacement : étage, salle ou stand (FS §2). Un étage n'a pas de parent, une salle a un
 * étage, un stand a une salle (vérifié par le domaine ; la base garantit seulement « étage ⇔
 * sans parent »).
 */
#[ORM\Entity(repositoryClass: LocationRepository::class)]
#[ORM\Table(name: 'location')]
#[ORM\Index(name: 'idx_location_venue_parent_position', columns: ['venue_id', 'parent_id', 'position'])]
class Location
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    public private(set) Uuid $id;

    /** Verrou optimiste (FS RT-04). */
    #[ORM\Version]
    #[ORM\Column(type: Types::INTEGER, options: ['default' => 1])]
    public private(set) int $version = 1;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true)]
    public ?Location $parent = null;

    /** Ordre d'affichage parmi les frères (LIEU-04). */
    #[ORM\Column(options: ['default' => 0])]
    public int $position = 0;

    /** Capacité indicative (LIEU-05). */
    #[ORM\Column(nullable: true, columnDefinition: 'INT DEFAULT NULL CHECK (capacity IS NULL OR capacity >= 0)')]
    public ?int $capacity = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $accessibilityNotes = null;

    /** LIEU-10. */
    #[ORM\Column(options: ['default' => true])]
    public bool $active = true;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Venue $venue,
        #[ORM\Column(length: 30, enumType: LocationType::class, columnDefinition: 'VARCHAR(30) NOT NULL CHECK ((type = \'floor\') = (parent_id IS NULL))')]
        public LocationType $type,
        #[ORM\Column(length: 120)]
        public string $name,
    ) {
        $this->id = Uuid::v7();
    }
}
