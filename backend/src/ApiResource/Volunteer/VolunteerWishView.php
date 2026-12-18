<?php

declare(strict_types=1);

namespace App\ApiResource\Volunteer;

use App\Entity\Enum\WishStatus;
use Symfony\Component\Uid\Uuid;

final readonly class VolunteerWishView
{
    public function __construct(
        public Uuid $id,
        public Uuid $postId,
        public string $postName,
        public \DateTimeImmutable $startsAt,
        public \DateTimeImmutable $endsAt,
        public WishStatus $status,
        public ?Uuid $shiftId = null,
        public ?string $comment = null,
    ) {
    }
}
