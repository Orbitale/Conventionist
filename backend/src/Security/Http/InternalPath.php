<?php

declare(strict_types=1);

namespace App\Security\Http;

/**
 * Chemin de retour interne (CPT-02) : seul un chemin de ce site est admis comme destination après
 * connexion ou dans un lien d'e-mail. `//hôte`, `/\hôte`, les schémas, les encodages équivalents et
 * les caractères de contrôle sont refusés. Même règle que le client (le serveur ne redirige
 * jamais lui-même ; il valide les chemins qu'il stocke ou place dans un e-mail).
 */
final class InternalPath
{
    public static function isSafe(string $path): bool
    {
        if ('' === $path || '/' !== $path[0] || \strlen($path) > 2000) {
            return false;
        }
        // Caractères de contrôle, espaces et antislash : jamais dans un chemin interne.
        if (1 === preg_match('/[\x00-\x20\x7F\\\\]/', $path)) {
            return false;
        }

        // Seule la partie « chemin » décide de la destination : la requête et le fragment sont
        // des données de la page.
        $raw = substr($path, 0, strcspn($path, '?#'));

        // Décodages successifs : `/%2F%2Fhôte`, `/%5Chôte`, `/%252F…` valent leurs formes décodées.
        $decoded = $raw;
        for ($i = 0; $i < 3; ++$i) {
            $next = rawurldecode($decoded);
            if ($next === $decoded) {
                break;
            }
            $decoded = $next;
        }
        if (rawurldecode($decoded) !== $decoded || 1 === preg_match('/[\x00-\x1F\x7F\\\\]/', $decoded)) {
            return false;
        }
        // Un séparateur encodé n'a aucun usage légitime dans un chemin de ce site.
        if (1 === preg_match('/%(2f|5c|25)/i', $raw)) {
            return false;
        }

        foreach ([$raw, $decoded] as $candidate) {
            // `//hôte` (URL relative au schéma), où que ce soit dans le chemin, et `/.//hôte`.
            if (str_contains($candidate, '//') || str_contains($candidate, '@')) {
                return false;
            }
            if (1 === preg_match('#(^|/)\.{1,2}(/|$)#', $candidate)) {
                return false;
            }
        }

        $parts = parse_url('http://internal.invalid'.$path);

        return \is_array($parts) && 'internal.invalid' === ($parts['host'] ?? null) && !isset($parts['user'], $parts['port']);
    }

    /**
     * Le chemin s'il est sûr, sinon `$fallback`.
     */
    public static function orDefault(?string $path, string $fallback = '/'): string
    {
        return null !== $path && self::isSafe($path) ? $path : $fallback;
    }
}
