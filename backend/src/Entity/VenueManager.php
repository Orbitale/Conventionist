<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\VenueManagerRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Gestionnaire d'un lieu (GL). N'existe qu'après acceptation d'une invitation (ROL-04), sauf
 * le créateur (ROL-02).
 */
#[ORM\Entity(repositoryClass: VenueManagerRepository::class)]
#[ORM\Table(name: 'venue_manager')]
#[ORM\UniqueConstraint(name: 'uniq_venue_manager_venue_user', columns: ['venue_id', 'user_id'])]
class VenueManager
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    public private(set) Uuid $id;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Venue $venue,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public User $user,
        /** Sert à la règle « un gestionnaire ajouté depuis moins de 7 jours ne retire pas un plus ancien » (ROL-04). */
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public \DateTimeImmutable $addedAt,
    ) {
        $this->id = Uuid::v7();
    }
}
