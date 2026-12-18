<?php

declare(strict_types=1);

namespace App\Badge;

/**
 * Génération des PDF de badges (ARCHITECTURE §3.5) : seul point d'entrée vers la bibliothèque PDF.
 * Rien d'autre que `src/Badge` n'en dépend.
 *
 * Garanties (SEC-16) : les textes sont dessinés tels quels, jamais interprétés (ni HTML, ni alias
 * de la bibliothèque) ; aucune ressource distante ; le seul contenu externe est l'image du logo,
 * passée en octets et réencodée.
 */
interface BadgeRenderer
{
    /**
     * Planches A4 portant les badges donnés, dans leur ordre ; contenu binaire du PDF.
     *
     * @throws RenderingTimeout si la génération dépasse 60 s
     */
    public function render(BadgeSheet $sheet): string;
}
