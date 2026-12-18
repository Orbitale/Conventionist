<?php

declare(strict_types=1);

namespace App\Entity;

use App\Entity\Enum\WishStatus;
use App\Repository\ShiftWishRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Souhait (BENO-R5) : créneau existant choisi (`shift`) ou plage proposée sur un poste.
 * `startsAt` / `endsAt` sont toujours renseignés (copie de l'horaire du créneau pour un
 * souhait de créneau).
 */
#[ORM\Entity(repositoryClass: ShiftWishRepository::class)]
#[ORM\Table(name: 'shift_wish')]
#[ORM\Index(name: 'idx_shift_wish_post_status', columns: ['post_id', 'status'])]
class ShiftWish
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    public private(set) Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public ?VolunteerShift $shift = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $comment = null;

    #[ORM\Column(length: 30, enumType: WishStatus::class)]
    public WishStatus $status = WishStatus::Pending;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $decidedAt = null;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Volunteer $volunteer,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false)]
        public VolunteerPost $post,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public \DateTimeImmutable $startsAt,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, columnDefinition: 'TIMESTAMP(0) WITH TIME ZONE NOT NULL CHECK (ends_at > starts_at)')]
        public \DateTimeImmutable $endsAt,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public \DateTimeImmutable $createdAt,
    ) {
        $this->id = Uuid::v7();
    }
}
