<?php

declare(strict_types=1);

namespace App\ApiResource\Volunteer;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class VolunteerDecisionInput
{
    public function __construct(
        #[Assert\Positive]
        public int $version,
        #[Assert\Length(max: 2000)]
        public ?string $message = null,
        /** Requis si la candidature acceptée a des affectations à retirer. */
        public bool $confirm = false,
    ) {
    }
}
