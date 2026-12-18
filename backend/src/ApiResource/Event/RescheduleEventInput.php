<?php

declare(strict_types=1);

namespace App\ApiResource\Event;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class RescheduleEventInput
{
    public function __construct(
        public \DateTimeImmutable $startsAt,
        public \DateTimeImmutable $endsAt,
        /** Non modifiable une fois l'évènement publié ; avant, le changement conserve les heures locales. */
        #[Assert\Timezone]
        public string $timezone,
        #[Assert\Positive]
        public int $version,
    ) {
    }
}
