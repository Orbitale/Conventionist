<?php

declare(strict_types=1);

namespace App\ApiResource\Account\Input;

use App\Security\Validation\PlainName;
use Symfony\Component\Validator\Constraints as Assert;

final class UpdateMeInput
{
    #[Assert\NotBlank]
    #[PlainName]
    public string $displayName = '';

    #[Assert\NotBlank]
    #[Assert\Length(max: 5)]
    public string $locale = '';

    /** Version lue (verrou optimiste, FS RT-04). */
    #[Assert\NotNull]
    #[Assert\Positive]
    public ?int $version = null;
}
