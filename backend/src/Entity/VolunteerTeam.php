<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\VolunteerTeamRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Équipe bénévole d'un évènement (BENO-01).
 */
#[ORM\Entity(repositoryClass: VolunteerTeamRepository::class)]
#[ORM\Table(name: 'volunteer_team')]
class VolunteerTeam
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    public private(set) Uuid $id;

    /** Verrou optimiste (FS RT-04). */
    #[ORM\Version]
    #[ORM\Column(type: Types::INTEGER, options: ['default' => 1])]
    public private(set) int $version = 1;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $description = null;

    #[ORM\Column(options: ['default' => 0])]
    public int $position = 0;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Event $event,
        #[ORM\Column(length: 120)]
        public string $name,
        #[ORM\Column(length: 7)]
        public string $color,
    ) {
        $this->id = Uuid::v7();
    }
}
