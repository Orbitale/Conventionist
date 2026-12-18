<?php

declare(strict_types=1);

namespace App\ApiResource\Volunteer;

use App\ApiResource\Common\Rules;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class UpdateVolunteerInput
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(max: 120)]
        #[Assert\Regex(pattern: Rules::NAME_FORBIDDEN, match: false, message: 'name.forbidden')]
        public string $name,
        #[Assert\Positive]
        public int $version,
        #[Assert\Email]
        #[Assert\Length(max: 254)]
        public ?string $email = null,
        #[Assert\Length(max: 30)]
        #[Assert\Regex(pattern: Rules::PHONE, message: 'phone.invalid')]
        public ?string $phone = null,
        #[Assert\Length(max: 2000)]
        public ?string $skills = null,
        #[Assert\Length(max: 2000)]
        public ?string $internalNotes = null,
    ) {
    }
}
