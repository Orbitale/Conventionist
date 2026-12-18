<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\LocationEquipmentRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Matériel disponible d'un emplacement (LIEU-05).
 */
#[ORM\Entity(repositoryClass: LocationEquipmentRepository::class)]
#[ORM\Table(name: 'location_equipment')]
class LocationEquipment
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    public private(set) Uuid $id;

    #[ORM\Column(options: ['default' => 1], columnDefinition: 'INT DEFAULT 1 NOT NULL CHECK (quantity >= 1)')]
    public int $quantity = 1;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Location $location,
        #[ORM\Column(length: 120)]
        public string $name,
    ) {
        $this->id = Uuid::v7();
    }
}
