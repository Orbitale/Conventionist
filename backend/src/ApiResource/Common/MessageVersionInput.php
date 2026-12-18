<?php

declare(strict_types=1);

namespace App\ApiResource\Common;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class MessageVersionInput
{
    public function __construct(
        #[Assert\Positive]
        public int $version,
        #[Assert\Length(max: 2000)]
        public ?string $message = null,
    ) {
    }
}
