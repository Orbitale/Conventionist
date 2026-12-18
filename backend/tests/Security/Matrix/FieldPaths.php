<?php

declare(strict_types=1);

namespace App\Tests\Security\Matrix;

/**
 * Liste exacte des champs d'un corps de réponse, récursivement (SECURITY §3) : `member[].id`,
 * `relations[].label`… Les clés JSON-LD (`@id`, `@type`, `@context`) et l'enveloppe de collection
 * (`totalItems`, `view`, `search`) ne sont pas des champs métier.
 *
 * Dans une liste attendue, `chemin.*` déclare un objet libre (dictionnaire de données sans schéma,
 * par exemple `data.*` dans le journal d'audit) : ses clés ne sont pas comparées.
 */
final class FieldPaths
{
    private const array ENVELOPE = ['totalItems', 'view', 'search'];

    /**
     * @param array<mixed> $body
     *
     * @return list<string>
     */
    public static function of(array $body): array
    {
        $paths = [];
        self::collect($body, '', $paths, true);
        $paths = array_keys($paths);
        sort($paths);

        return $paths;
    }

    /**
     * Compare aux champs attendus ; renvoie les écarts (vide si identique).
     *
     * @param array<mixed> $body
     * @param list<string> $expected
     *
     * @return array{unexpected: list<string>, missing: list<string>}
     */
    public static function diff(array $body, array $expected): array
    {
        $opaque = [];
        foreach ($expected as $path) {
            if (str_ends_with($path, '.*')) {
                $opaque[] = substr($path, 0, -2);
            }
        }
        $actual = [];
        foreach (self::of($body) as $path) {
            $hidden = array_any($opaque, static fn (string $prefix): bool => str_starts_with($path, $prefix.'.') || str_starts_with($path, $prefix.'[]'));
            if (!$hidden) {
                $actual[] = $path;
            }
        }
        $expected = array_map(static fn (string $p): string => str_ends_with($p, '.*') ? substr($p, 0, -2) : $p, $expected);
        // Un objet imbriqué ou une liste vide n'expose que son chemin parent : les sous-chemins
        // attendus d'un parent présent mais vide ne sont pas « manquants ».
        $missing = [];
        foreach (array_diff($expected, $actual) as $path) {
            $parent = preg_replace('/(\[\])?\.[^.]+$/', '', $path);
            $parentKnown = $parent !== $path && (\in_array($parent, $actual, true) || \in_array($parent, $expected, true));
            if (!$parentKnown || !self::isEmptyAt($body, (string) $parent)) {
                $missing[] = $path;
            }
        }

        return ['unexpected' => array_values(array_diff($actual, $expected)), 'missing' => $missing];
    }

    /**
     * @param array<mixed>        $value
     * @param array<string, true> $paths
     */
    private static function collect(array $value, string $prefix, array &$paths, bool $root = false): void
    {
        if (array_is_list($value)) {
            foreach ($value as $item) {
                if (\is_array($item)) {
                    self::collect($item, $prefix.'[]', $paths);
                }
            }

            return;
        }
        foreach ($value as $key => $item) {
            $key = (string) $key;
            if (str_starts_with($key, '@') || ($root && \in_array($key, self::ENVELOPE, true))) {
                continue;
            }
            $path = '' === $prefix ? $key : $prefix.'.'.$key;
            $paths[$path] = true;
            if (\is_array($item)) {
                self::collect($item, $path, $paths);
            }
        }
    }

    /**
     * @param array<mixed> $body
     */
    private static function isEmptyAt(array $body, string $path): bool
    {
        $values = [$body];
        foreach (explode('.', $path) as $segment) {
            $list = str_ends_with($segment, '[]');
            $key = $list ? substr($segment, 0, -2) : $segment;
            $next = [];
            foreach ($values as $value) {
                if (!\is_array($value) || !\array_key_exists($key, $value)) {
                    continue;
                }
                if ($list && \is_array($value[$key])) {
                    array_push($next, ...array_values($value[$key]));
                } else {
                    $next[] = $value[$key];
                }
            }
            $values = $next;
        }

        return array_all($values, static fn (mixed $v): bool => null === $v || [] === $v);
    }
}
