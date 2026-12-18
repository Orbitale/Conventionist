<?php

declare(strict_types=1);

namespace App\ApiResource\Volunteer;

use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class VolunteerShiftInput
{
    public function __construct(
        public \DateTimeImmutable $startsAt,
        public \DateTimeImmutable $endsAt,
        #[Assert\Range(min: 0, max: 10000)]
        public int $minVolunteers = 1,
        /** Vide = pas de plafond. */
        #[Assert\Range(min: 0, max: 10000)]
        #[Assert\GreaterThanOrEqual(propertyPath: 'minVolunteers')]
        public ?int $maxVolunteers = null,
        public bool $selfService = false,
        /** Lien indicatif vers une séance de l'évènement (BENO-R2). */
        public ?Uuid $sessionId = null,
    ) {
    }
}
