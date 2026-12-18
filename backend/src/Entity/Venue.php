<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\VenueRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Lieu d'accueil (FS §4.3). Ses emplacements forment un arbre étages → salles → stands
 * (`Location`).
 */
#[ORM\Entity(repositoryClass: VenueRepository::class)]
#[ORM\Table(name: 'venue')]
class Venue
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    public private(set) Uuid $id;

    /** Verrou optimiste (FS RT-04). */
    #[ORM\Version]
    #[ORM\Column(type: Types::INTEGER, options: ['default' => 1])]
    public private(set) int $version = 1;

    #[ORM\Column(length: 120, nullable: true)]
    public ?string $city = null;

    /** Coordonnées du lieu (texte brut, LIEU-03). */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $contactDetails = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $accessInfo = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $accessibilityInfo = null;

    public function __construct(
        #[ORM\Column(length: 120)]
        public string $name,
        #[ORM\Column(type: Types::TEXT)]
        public string $address,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public \DateTimeImmutable $createdAt,
    ) {
        $this->id = Uuid::v7();
    }
}
