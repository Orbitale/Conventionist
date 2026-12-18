<?php

declare(strict_types=1);

namespace App\Entity;

use App\Entity\Enum\AssignmentOrigin;
use App\Entity\Enum\AssignmentStatus;
use App\Repository\ShiftAssignmentRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Affectation d'un bénévole à un créneau (BENO-R5). Au plus une affectation active par
 * bénévole et par créneau (index unique partiel).
 */
#[ORM\Entity(repositoryClass: ShiftAssignmentRepository::class)]
#[ORM\Table(name: 'shift_assignment')]
#[ORM\UniqueConstraint(name: 'uniq_shift_assignment_active', columns: ['shift_id', 'volunteer_id'], options: ['where' => '(((status)::text = \'assigned\'::text) OR ((status)::text = \'present\'::text) OR ((status)::text = \'done\'::text))'])]
#[ORM\Index(name: 'idx_shift_assignment_volunteer', columns: ['volunteer_id'])]
class ShiftAssignment
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    public private(set) Uuid $id;

    /** Verrou optimiste (FS RT-04). */
    #[ORM\Version]
    #[ORM\Column(type: Types::INTEGER, options: ['default' => 1])]
    public private(set) int $version = 1;

    #[ORM\Column(length: 30, enumType: AssignmentStatus::class)]
    public AssignmentStatus $status = AssignmentStatus::Assigned;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?ShiftWish $wish = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $arrivedAt = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $leftAt = null;

    /** Pointage « déclaré par l'animateur » (PROP-11). */
    #[ORM\Column(options: ['default' => false])]
    public bool $hostDeclared = false;

    /** Contrôle de disponibilité forcé (BENO-07). */
    #[ORM\Column(options: ['default' => false])]
    public bool $availabilityForced = false;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?User $createdBy = null;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false)]
        public VolunteerShift $shift,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Volunteer $volunteer,
        #[ORM\Column(length: 30, enumType: AssignmentOrigin::class)]
        public AssignmentOrigin $origin,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public \DateTimeImmutable $createdAt,
    ) {
        $this->id = Uuid::v7();
    }
}
