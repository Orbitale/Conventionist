<?php

declare(strict_types=1);

namespace App\ApiResource\Volunteer;

use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class UpdateVolunteerShiftInput
{
    public function __construct(
        /** Déplacer un créneau vers un autre poste est permis. */
        public Uuid $postId,
        public \DateTimeImmutable $startsAt,
        public \DateTimeImmutable $endsAt,
        #[Assert\Positive]
        public int $version,
        #[Assert\Range(min: 0, max: 10000)]
        public int $minVolunteers = 1,
        #[Assert\Range(min: 0, max: 10000)]
        #[Assert\GreaterThanOrEqual(propertyPath: 'minVolunteers')]
        public ?int $maxVolunteers = null,
        public bool $selfService = false,
        public ?Uuid $sessionId = null,
    ) {
    }
}
