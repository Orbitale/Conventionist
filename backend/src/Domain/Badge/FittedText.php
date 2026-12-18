<?php

declare(strict_types=1);

namespace App\Domain\Badge;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Texte ajusté à une largeur : corps retenu et lignes à dessiner.
 */
#[Exclude]
final readonly class FittedText
{
    /**
     * @param list<string> $lines
     */
    public function __construct(
        public array $lines,
        public float $sizePt,
        public bool $truncated = false,
    ) {
    }
}
