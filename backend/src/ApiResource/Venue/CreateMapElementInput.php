<?php

declare(strict_types=1);

namespace App\ApiResource\Venue;

use App\ApiResource\Common\PointInput;
use App\Entity\Enum\MapShape;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class CreateMapElementInput
{
    /**
     * @param list<PointInput> $points
     */
    public function __construct(
        /** Emplacement actif du lieu, pas encore placé sur ce plan. */
        public Uuid $locationId,
        public MapShape $shape,
        /** Un point (marqueur) ou 3 à 50 sommets (polygone). */
        #[Assert\Valid]
        #[Assert\Count(min: 1, max: 50)]
        public array $points,
    ) {
    }
}
