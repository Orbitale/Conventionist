<?php

declare(strict_types=1);

namespace App\ApiResource\Common;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Jeton d'un lien signé, lu dans le fragment d'URL et envoyé dans le corps (SEC-13).
 */
final readonly class TokenInput
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(min: 32, max: 128)]
        public string $token,
    ) {
    }
}
