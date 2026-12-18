<?php

declare(strict_types=1);

namespace App\ApiResource\Volunteer;

use App\ApiResource\Common\Rules;
use App\ApiResource\Common\TimeRangeInput;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class UpdateVolunteerByLinkInput
{
    /**
     * @param list<TimeRangeInput> $availabilities
     */
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(min: 32, max: 128)]
        public string $token,
        #[Assert\NotBlank]
        #[Assert\Length(max: 120)]
        #[Assert\Regex(pattern: Rules::NAME_FORBIDDEN, match: false, message: 'name.forbidden')]
        public string $name,
        #[Assert\Length(max: 30)]
        #[Assert\Regex(pattern: Rules::PHONE, message: 'phone.invalid')]
        public ?string $phone = null,
        #[Assert\Length(max: 2000)]
        public ?string $skills = null,
        #[Assert\Valid]
        #[Assert\Count(max: 100)]
        public array $availabilities = [],
        #[Assert\Length(max: 2000)]
        public ?string $availabilityComment = null,
        public bool $anywhere = false,
    ) {
    }
}
