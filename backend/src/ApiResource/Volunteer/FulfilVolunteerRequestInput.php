<?php

declare(strict_types=1);

namespace App\ApiResource\Volunteer;

use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Transformer une demande d'animateur en créneau bénévole lié à la séance.
 */
final readonly class FulfilVolunteerRequestInput
{
    public function __construct(
        public Uuid $postId,
        public \DateTimeImmutable $startsAt,
        public \DateTimeImmutable $endsAt,
        #[Assert\Range(min: 0, max: 10000)]
        public int $minVolunteers = 1,
        #[Assert\Range(min: 0, max: 10000)]
        public ?int $maxVolunteers = null,
        public bool $selfService = false,
    ) {
    }
}
