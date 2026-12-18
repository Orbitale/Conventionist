<?php

declare(strict_types=1);

namespace App\ApiResource\Badge;

use App\ApiResource\Common\Rules;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class UpdateBadgeEntryInput
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(max: 120)]
        #[Assert\Regex(pattern: Rules::NAME_FORBIDDEN, match: false, message: 'name.forbidden')]
        public string $name,
        #[Assert\Positive]
        public int $version,
        #[Assert\Length(max: 120)]
        public ?string $secondaryLine = null,
    ) {
    }
}
