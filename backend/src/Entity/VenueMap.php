<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\VenueMapRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Plan d'un lieu (FS §4.4) : image de fond et éléments numérotés.
 */
#[ORM\Entity(repositoryClass: VenueMapRepository::class)]
#[ORM\Table(name: 'venue_map')]
class VenueMap
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    public private(set) Uuid $id;

    /** Verrou optimiste (FS RT-04). */
    #[ORM\Version]
    #[ORM\Column(type: Types::INTEGER, options: ['default' => 1])]
    public private(set) int $version = 1;

    /** Emplacement « sujet » facultatif (PLAN-02). */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?Location $subject = null;

    #[ORM\Column(options: ['default' => false])]
    public bool $published = false;

    #[ORM\Column(options: ['default' => 0])]
    public int $position = 0;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Venue $venue,
        #[ORM\Column(length: 120)]
        public string $name,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false)]
        public StoredFile $image,
    ) {
        $this->id = Uuid::v7();
    }
}
