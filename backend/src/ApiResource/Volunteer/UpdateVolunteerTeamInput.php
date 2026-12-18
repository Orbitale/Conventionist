<?php

declare(strict_types=1);

namespace App\ApiResource\Volunteer;

use App\ApiResource\Common\Rules;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class UpdateVolunteerTeamInput
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(max: 120)]
        #[Assert\Regex(pattern: Rules::NAME_FORBIDDEN, match: false, message: 'name.forbidden')]
        public string $name,
        #[Assert\Regex(pattern: Rules::COLOR, message: 'color.invalid')]
        public string $color,
        #[Assert\Positive]
        public int $version,
        #[Assert\Length(max: 2000)]
        public ?string $description = null,
    ) {
    }
}
