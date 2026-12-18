<?php

declare(strict_types=1);

namespace App\ApiResource\Volunteer;

use Symfony\Component\Uid\Uuid;

final readonly class AssignVolunteerInput
{
    public function __construct(
        public Uuid $volunteerId,
        /** Seul contrôle forçable : les plages de disponibilité déclarées (BENO-07). */
        public bool $forceAvailability = false,
    ) {
    }
}
