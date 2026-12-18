<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\VolunteerPostRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Poste bénévole (BENO-R1, BENO-R4) : « interne » par défaut.
 */
#[ORM\Entity(repositoryClass: VolunteerPostRepository::class)]
#[ORM\Table(name: 'volunteer_post')]
#[ORM\Index(name: 'idx_volunteer_post_event_team', columns: ['event_id', 'team_id'])]
class VolunteerPost
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    public private(set) Uuid $id;

    /** Verrou optimiste (FS RT-04). */
    #[ORM\Version]
    #[ORM\Column(type: Types::INTEGER, options: ['default' => 1])]
    public private(set) int $version = 1;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?VolunteerTeam $team = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $publicDescription = null;

    /** Consignes : GE, RE de l'équipe et bénévoles affectés seulement. */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $instructions = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $desiredSkills = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true)]
    public ?Location $location = null;

    /** Lieu en texte libre (« parking », « itinérant »). */
    #[ORM\Column(length: 120, nullable: true)]
    public ?string $freeLocation = null;

    #[ORM\Column(options: ['default' => false])]
    public bool $public = false;

    #[ORM\Column(options: ['default' => 0])]
    public int $position = 0;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Event $event,
        #[ORM\Column(length: 120)]
        public string $name,
    ) {
        $this->id = Uuid::v7();
    }
}
