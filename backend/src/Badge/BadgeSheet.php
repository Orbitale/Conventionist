<?php

declare(strict_types=1);

namespace App\Badge;

use App\Entity\Enum\BadgeFormat;
use App\Entity\Enum\BadgeKind;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Une génération : le modèle commun (BADGE-04) et les badges à imprimer.
 */
#[Exclude]
final readonly class BadgeSheet
{
    /**
     * @param string          $color `#RRGGBB`
     * @param string|null     $logo  octets d'une image du stockage local
     * @param list<BadgeFace> $faces
     */
    public function __construct(
        public BadgeFormat $format,
        public BadgeKind $kind,
        public string $eventName,
        public string $printedLabel,
        public string $color,
        public ?string $logo,
        public array $faces,
    ) {
    }
}
