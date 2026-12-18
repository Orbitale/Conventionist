<?php

declare(strict_types=1);

namespace App\ApiResource\Common;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Opération métier sur un objet versionné : transmet la version lue (RT-04).
 */
final readonly class VersionInput
{
    public function __construct(
        #[Assert\Positive]
        public int $version,
    ) {
    }
}
