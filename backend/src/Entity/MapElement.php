<?php

declare(strict_types=1);

namespace App\Entity;

use App\Entity\Enum\MapShape;
use App\Repository\MapElementRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Élément d'un plan : un emplacement placé (PLAN-03). `number` est unique par plan (SEC-14) ;
 * il n'est NULL que pendant la transaction d'échange ou de renumérotation.
 */
#[ORM\Entity(repositoryClass: MapElementRepository::class)]
#[ORM\Table(name: 'map_element')]
#[ORM\UniqueConstraint(name: 'uniq_map_element_number', columns: ['map_id', 'number'])]
#[ORM\UniqueConstraint(name: 'uniq_map_element_location', columns: ['map_id', 'location_id'])]
class MapElement
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    public private(set) Uuid $id;

    /** Verrou optimiste (FS RT-04). */
    #[ORM\Version]
    #[ORM\Column(type: Types::INTEGER, options: ['default' => 1])]
    public private(set) int $version = 1;

    #[ORM\Column(nullable: true, columnDefinition: 'INT DEFAULT NULL CHECK (number IS NULL OR (number BETWEEN 1 AND 9999))')]
    public ?int $number = null;

    #[ORM\Column(options: ['default' => false])]
    public bool $labelHidden = false;

    /**
     * @param list<array{x: float, y: float}> $points
     */
    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public VenueMap $map,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false)]
        public Location $location,
        #[ORM\Column(length: 30, enumType: MapShape::class)]
        public MapShape $shape,
        /** Coordonnées relatives 0–1 : un point (marqueur) ou 3 à 50 sommets (polygone). */
        #[ORM\Column(type: Types::JSON)]
        public array $points,
    ) {
        $this->id = Uuid::v7();
    }
}
