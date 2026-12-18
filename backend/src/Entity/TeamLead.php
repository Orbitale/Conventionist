<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\TeamLeadRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Responsable d'équipe (RE), après acceptation d'une invitation.
 */
#[ORM\Entity(repositoryClass: TeamLeadRepository::class)]
#[ORM\Table(name: 'team_lead')]
#[ORM\UniqueConstraint(name: 'uniq_team_lead_team_user', columns: ['team_id', 'user_id'])]
class TeamLead
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    public private(set) Uuid $id;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public VolunteerTeam $team,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false)]
        public User $user,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public \DateTimeImmutable $addedAt,
    ) {
        $this->id = Uuid::v7();
    }
}
