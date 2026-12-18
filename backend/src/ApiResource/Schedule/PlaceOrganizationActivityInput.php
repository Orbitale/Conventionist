<?php

declare(strict_types=1);

namespace App\ApiResource\Schedule;

use Symfony\Component\Uid\Uuid;

final readonly class PlaceOrganizationActivityInput
{
    public function __construct(
        /** Activité de l'organisation de cet évènement (SEC-07). */
        public Uuid $activityId,
    ) {
    }
}
