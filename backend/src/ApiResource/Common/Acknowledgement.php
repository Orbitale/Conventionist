<?php

declare(strict_types=1);

namespace App\ApiResource\Common;

/**
 * Réponse neutre, identique que l'adresse soit connue ou non (SEC-04).
 */
final readonly class Acknowledgement
{
    public function __construct(
        public bool $accepted,
        /** Présent seulement en mode démonstration, pour la session émettrice (SEC-19). */
        public ?string $demoLink = null,
    ) {
    }
}
