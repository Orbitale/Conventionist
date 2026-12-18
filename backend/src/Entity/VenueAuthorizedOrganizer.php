<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\VenueAuthorizedOrganizerRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Compte autorisé à créer des évènements sur le lieu (LIEU-11) ; aucun autre droit sur le
 * lieu.
 */
#[ORM\Entity(repositoryClass: VenueAuthorizedOrganizerRepository::class)]
#[ORM\Table(name: 'venue_authorized_organizer')]
#[ORM\UniqueConstraint(name: 'uniq_venue_authorized_organizer_venue_user', columns: ['venue_id', 'user_id'])]
class VenueAuthorizedOrganizer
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
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public \DateTimeImmutable $addedAt,
    ) {
        $this->id = Uuid::v7();
    }
}
