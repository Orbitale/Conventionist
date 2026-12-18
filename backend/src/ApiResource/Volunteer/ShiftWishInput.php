<?php

declare(strict_types=1);

namespace App\ApiResource\Volunteer;

use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Un créneau existant (`shiftId`) ou une plage proposée sur le poste (`startsAt`, `endsAt`).
 */
final readonly class ShiftWishInput
{
    public function __construct(
        /** Poste proposé au public. */
        public Uuid $postId,
        public ?Uuid $shiftId = null,
        public ?\DateTimeImmutable $startsAt = null,
        public ?\DateTimeImmutable $endsAt = null,
        #[Assert\Length(max: 2000)]
        public ?string $comment = null,
    ) {
    }
}
