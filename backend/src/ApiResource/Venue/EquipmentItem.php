<?php

declare(strict_types=1);

namespace App\ApiResource\Venue;

final readonly class EquipmentItem
{
    public function __construct(
        public string $name,
        public int $quantity,
    ) {
    }
}
