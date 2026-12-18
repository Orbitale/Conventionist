<?php

declare(strict_types=1);

namespace App\Security\Http;

/**
 * Contexte de désérialisation des DTO d'écriture (SEC-06) : un champ inconnu ou non autorisé est
 * refusé par un 400 `unknown_field`, jamais ignoré.
 *
 *     new Post(…, denormalizationContext: Strict::INPUT, strictQueryParameterValidation: true)
 */
final class Strict
{
    public const array INPUT = ['allow_extra_attributes' => false];
    /**
     * Contexte de sérialisation des sorties : un champ nul est **présent** (`null`), comme
     * l'annonce `#[ApiProperty(required: true)]` — sans cela API Platform l'omettrait.
     *
     *     #[ApiResource(…, normalizationContext: Strict::OUTPUT)]
     */
    public const array OUTPUT = ['skip_null_values' => false];
    /** Réponses à ne jamais mettre en cache hors ligne (SEC-15). */
    public const array NO_OFFLINE_CACHE = ['X-Offline-Cache' => 'deny'];
}
