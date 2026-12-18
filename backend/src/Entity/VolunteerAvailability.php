<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\VolunteerAvailabilityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Plage de disponibilité déclarée (une ou plusieurs par jour).
 */
#[ORM\Entity(repositoryClass: VolunteerAvailabilityRepository::class)]
#[ORM\Table(name: 'volunteer_availability')]
class VolunteerAvailability
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    public private(set) Uuid $id;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Volunteer $volunteer,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public \DateTimeImmutable $startsAt,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, columnDefinition: 'TIMESTAMP(0) WITH TIME ZONE NOT NULL CHECK (ends_at > starts_at)')]
        public \DateTimeImmutable $endsAt,
    ) {
        $this->id = Uuid::v7();
    }
}
