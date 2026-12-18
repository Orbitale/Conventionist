<?php

declare(strict_types=1);

namespace App\ApiResource\Schedule;

use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class CreateTimeSlotInput
{
    public function __construct(
        /** Emplacement actif du lieu de l'évènement (SEC-07). */
        public Uuid $locationId,
        public \DateTimeImmutable $startsAt,
        public \DateTimeImmutable $endsAt,
        /** « Occupe tout l'emplacement » (PROG-R2). */
        public bool $exclusive = true,
        public bool $proposable = false,
        #[Assert\Length(max: 2000)]
        public ?string $equipment = null,
    ) {
    }
}
