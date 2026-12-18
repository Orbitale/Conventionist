<?php

declare(strict_types=1);

namespace App\ApiResource\Badge;

use App\ApiResource\Common\Rules;
use App\Entity\Enum\BadgeFormat;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class BadgeTypeInput
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(max: 120)]
        #[Assert\Regex(pattern: Rules::NAME_FORBIDDEN, match: false, message: 'name.forbidden')]
        public string $name,
        #[Assert\NotBlank]
        #[Assert\Length(max: 40)]
        public string $printedLabel,
        #[Assert\Regex(pattern: Rules::COLOR, message: 'color.invalid')]
        public string $color,
        public BadgeFormat $format = BadgeFormat::Card86x54,
        /** Fichier envoyé par `uploadEventFile` (`purpose=badge_logo`). */
        public ?Uuid $logoId = null,
    ) {
    }
}
