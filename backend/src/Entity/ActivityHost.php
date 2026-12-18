<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\ActivityHostRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Animateur d'une activité (AN), après acceptation d'une invitation pour les co-animateurs.
 */
#[ORM\Entity(repositoryClass: ActivityHostRepository::class)]
#[ORM\Table(name: 'activity_host')]
#[ORM\UniqueConstraint(name: 'uniq_activity_host_activity_user', columns: ['activity_id', 'user_id'])]
class ActivityHost
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    public private(set) Uuid $id;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Activity $activity,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false)]
        public User $user,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public \DateTimeImmutable $addedAt,
    ) {
        $this->id = Uuid::v7();
    }
}
