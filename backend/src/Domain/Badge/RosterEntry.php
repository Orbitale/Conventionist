<?php

declare(strict_types=1);

namespace App\Domain\Badge;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Entrée automatique existante, vue par le recalcul.
 */
#[Exclude]
final readonly class RosterEntry
{
    /**
     * @param string|null $personKey nul si la fiche, le compte ou l'activité d'origine a disparu
     * @param bool        $retouched modifiée à la main : plus aucune mise à jour automatique du texte
     */
    public function __construct(
        public string $id,
        public ?string $personKey,
        public ?string $secondaryLine,
        public bool $toRemove,
        public bool $retouched,
    ) {
    }
}
