<?php

declare(strict_types=1);

namespace App\ApiResource\Event;

use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class SetEventDisplayedMapsInput
{
    /**
     * @param list<Uuid> $mapIds
     */
    public function __construct(
        /** Plans publiés du lieu de l'évènement, dans l'ordre d'affichage (SEC-07). */
        #[Assert\Count(max: 50)]
        public array $mapIds,
        #[Assert\Positive]
        public int $version,
    ) {
    }
}
