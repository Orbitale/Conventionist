<?php

declare(strict_types=1);

namespace App\ApiResource\Venue;

use Symfony\Component\Uid\Uuid;

final readonly class MapNumberChange
{
    public function __construct(
        public Uuid $elementId,
        public string $locationFullName,
        public int $oldNumber,
        public int $newNumber,
    ) {
    }
}
