<?php

declare(strict_types=1);

namespace App\ApiResource\Schedule;

use App\Entity\Enum\SessionAccess;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class UpdateSessionSettingsInput
{
    public function __construct(
        public bool $visible,
        public SessionAccess $access,
        public bool $registrationsOpen,
        #[Assert\Positive]
        public int $version,
        /** Vide = illimitée. */
        #[Assert\Range(min: 0, max: 100000)]
        public ?int $capacity = null,
        #[Assert\Range(min: 1, max: 1000)]
        public int $maxGroupSize = 10,
        #[Assert\Length(max: 2000)]
        public ?string $attendeeMessage = null,
        /** Requis pour masquer une séance ayant des inscrits. */
        public bool $confirm = false,
    ) {
    }
}
