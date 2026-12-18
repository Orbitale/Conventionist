<?php

declare(strict_types=1);

namespace App\ApiResource\Venue;

use App\ApiResource\Common\Point;
use App\Entity\Enum\LocationType;
use App\Entity\Enum\MapShape;
use Symfony\Component\Uid\Uuid;

final readonly class MapViewElement
{
    /**
     * @param list<Point> $points
     */
    public function __construct(
        public Uuid $id,
        public Uuid $locationId,
        public string $fullName,
        public LocationType $type,
        public MapShape $shape,
        public array $points,
        public int $number,
        public bool $labelHidden,
    ) {
    }
}
