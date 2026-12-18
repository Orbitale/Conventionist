<?php

declare(strict_types=1);

namespace App\ApiResource\Volunteer;

use App\Entity\Enum\AssignmentOrigin;
use App\Entity\Enum\AssignmentStatus;
use Symfony\Component\Uid\Uuid;

final readonly class VolunteerAssignmentView
{
    public function __construct(
        public Uuid $id,
        public Uuid $shiftId,
        public Uuid $postId,
        public string $postName,
        public \DateTimeImmutable $startsAt,
        public \DateTimeImmutable $endsAt,
        public AssignmentStatus $status,
        public AssignmentOrigin $origin,
        public ?\DateTimeImmutable $arrivedAt = null,
        public ?\DateTimeImmutable $leftAt = null,
    ) {
    }
}
