<?php

declare(strict_types=1);

namespace App\ApiResource\Event;

final readonly class ChecklistItem
{
    public function __construct(
        /** `venue_set`, `dates_consistent`, `description_set`, `slug_available` ; programme : `visible_session`. */
        public string $code,
        public bool $ok,
    ) {
    }
}
