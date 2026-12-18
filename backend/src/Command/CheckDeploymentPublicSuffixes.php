<?php

declare(strict_types=1);

namespace App\Command;

/**
 * Domaine enregistrable d'un hôte, d'après la liste des suffixes publics embarquée (SEC-27).
 * Utilisé par la seule commande `app:check-deployment`.
 */
final class CheckDeploymentPublicSuffixes
{
    /** @var array<string, true>|null règles exactes et jokers (`*.ck`) */
    private ?array $rules = null;
    /** @var array<string, true> exceptions (`!www.ck`) */
    private array $exceptions = [];
    /** @var array<string, true> règles de la section « domaines privés » (hébergeurs mutualisés) */
    private array $private = [];

    public function __construct(private readonly string $file = __DIR__.'/CheckDeploymentData/public_suffix_list.dat')
    {
    }

    /**
     * Domaine enregistrable (suffixe public + un libellé), ou nul si l'hôte est lui-même un suffixe
     * public, une adresse IP ou un nom sans point.
     *
     * @param bool $withPrivateSuffixes faux = ne tenir compte que des suffixes des registres (ICANN)
     */
    public function registrableDomain(string $host, bool $withPrivateSuffixes = true): ?string
    {
        $host = strtolower(rtrim($host, '.'));
        if ('' === $host || false !== filter_var(trim($host, '[]'), \FILTER_VALIDATE_IP) || !str_contains($host, '.')) {
            return null;
        }
        $ascii = idn_to_ascii($host, \IDNA_DEFAULT, \INTL_IDNA_VARIANT_UTS46);
        $labels = explode('.', false === $ascii ? $host : $ascii);
        $count = \count($labels);
        $rules = $this->rules();

        $suffixLength = 1; // règle implicite « * »
        for ($i = 0; $i < $count; ++$i) {
            $candidate = implode('.', \array_slice($labels, $i));
            $length = $count - $i;
            if ($this->has($this->exceptions, $candidate, $withPrivateSuffixes)) {
                $suffixLength = $length - 1;
                break;
            }
            if ($this->has($rules, $candidate, $withPrivateSuffixes)) {
                $suffixLength = max($suffixLength, $length);
                break;
            }
            if ($i + 1 < $count && $this->has($rules, '*.'.implode('.', \array_slice($labels, $i + 1)), $withPrivateSuffixes)) {
                $suffixLength = max($suffixLength, $length);
                break;
            }
        }

        return $count <= $suffixLength ? null : implode('.', \array_slice($labels, $count - $suffixLength - 1));
    }

    /**
     * @param array<string, true> $set
     */
    private function has(array $set, string $rule, bool $withPrivateSuffixes): bool
    {
        return isset($set[$rule]) && ($withPrivateSuffixes || !isset($this->private[$rule]));
    }

    /**
     * @return array<string, true>
     */
    private function rules(): array
    {
        if (null !== $this->rules) {
            return $this->rules;
        }

        $lines = @file($this->file, \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES);
        if (false === $lines) {
            throw new \RuntimeException(\sprintf('Liste des suffixes publics illisible : %s', $this->file));
        }

        $rules = [];
        $private = false;
        foreach ($lines as $line) {
            if (str_starts_with($line, '//')) {
                if (str_contains($line, '===BEGIN PRIVATE DOMAINS===')) {
                    $private = true;
                } elseif (str_contains($line, '===END PRIVATE DOMAINS===')) {
                    $private = false;
                }
                continue;
            }
            $rule = strtolower(trim((string) strtok($line, " \t")));
            if ('' === $rule) {
                continue;
            }
            $exception = '!' === $rule[0];
            $rule = ltrim($rule, '!');
            $prefix = str_starts_with($rule, '*.') ? '*.' : '';
            $ascii = idn_to_ascii(substr($rule, \strlen($prefix)), \IDNA_DEFAULT, \INTL_IDNA_VARIANT_UTS46);
            $rule = $prefix.(false === $ascii ? substr($rule, \strlen($prefix)) : $ascii);
            if ($exception) {
                $this->exceptions[$rule] = true;
            } else {
                $rules[$rule] = true;
            }
            if ($private) {
                $this->private[$rule] = true;
            }
        }

        return $this->rules = $rules;
    }
}
