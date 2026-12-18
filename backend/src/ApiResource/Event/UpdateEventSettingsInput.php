<?php

declare(strict_types=1);

namespace App\ApiResource\Event;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class UpdateEventSettingsInput
{
    public function __construct(
        public bool $proposalsOpen,
        public bool $registrationsOpen,
        public bool $volunteerApplicationsOpen,
        public bool $hostsManageRegistrations,
        public bool $accountRequiredForRegistration,
        #[Assert\Positive]
        public int $version,
        public ?\DateTimeImmutable $proposalsDeadline = null,
        public ?\DateTimeImmutable $registrationsOpenAt = null,
        public ?\DateTimeImmutable $volunteerApplicationsDeadline = null,
        /** Vide = taille maximale de groupe (INS-11). */
        #[Assert\Range(min: 1, max: 1000)]
        public ?int $maxConcurrentSeats = null,
    ) {
    }
}
