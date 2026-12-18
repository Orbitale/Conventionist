<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\RegistrationCompanionRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Nom d'un accompagnant (facultatif, INS-01).
 */
#[ORM\Entity(repositoryClass: RegistrationCompanionRepository::class)]
#[ORM\Table(name: 'registration_companion')]
class RegistrationCompanion
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    public private(set) Uuid $id;

    #[ORM\Column(options: ['default' => 0])]
    public int $position = 0;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Registration $registration,
        #[ORM\Column(length: 120)]
        public string $name,
    ) {
        $this->id = Uuid::v7();
    }
}
