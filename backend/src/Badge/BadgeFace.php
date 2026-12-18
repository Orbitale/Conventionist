<?php

declare(strict_types=1);

namespace App\Badge;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Ce qui est propre à un badge. `name` nul : badge vierge, avec un filet pour écrire le nom.
 */
#[Exclude]
final readonly class BadgeFace
{
    public function __construct(public ?string $name = null, public ?string $secondaryLine = null)
    {
    }
}
