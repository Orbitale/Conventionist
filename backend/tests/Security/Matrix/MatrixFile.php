<?php

declare(strict_types=1);

namespace App\Tests\Security\Matrix;

use Symfony\Component\Yaml\Yaml;

/**
 * Un fichier de matrice `tests/Security/matrix/<ressource>.yaml` (format : voir le README du
 * dossier). La lecture valide la forme : états déclarés, exigence citée, et **aucune case vide** —
 * chaque (opération, état) donne un résultat à chacun des acteurs, une seule fois.
 */
final readonly class MatrixFile
{
    /**
     * @param list<string>                                                                                                                                                                                    $states
     * @param array<string, array{fs: string, request: array<string, mixed>, cells: array<string, array<string, int>>, fields: array<string, array<string, list<string>>>, effects: bool, awaiting: ?string}> $operations
     */
    private function __construct(public string $resource, public array $states, public array $operations)
    {
    }

    public static function directory(): string
    {
        return \dirname(__DIR__).'/matrix';
    }

    /**
     * Fichiers de matrice, limités à `MATRIX_RESOURCES` (liste séparée par des virgules) s'il est défini.
     *
     * @return array<string, self>
     */
    public static function all(bool $filtered = true): array
    {
        $only = $filtered ? array_filter(array_map(trim(...), explode(',', (string) getenv('MATRIX_RESOURCES')))) : [];
        $files = [];
        foreach (glob(self::directory().'/*.yaml') ?: [] as $path) {
            $name = basename($path, '.yaml');
            if (str_starts_with($name, '_') || ([] !== $only && !\in_array($name, $only, true))) {
                continue;
            }
            $files[$name] = self::load($path);
        }

        return $files;
    }

    public static function load(string $path): self
    {
        $name = basename($path, '.yaml');
        $data = Yaml::parseFile($path);
        $fail = static fn (string $message): never => throw new \InvalidArgumentException(\sprintf('matrix/%s.yaml : %s', $name, $message));

        if (!\is_array($data) || ($data['resource'] ?? null) !== $name) {
            $fail('la clé « resource » doit valoir le nom du fichier.');
        }
        $states = $data['states'] ?? null;
        if (!\is_array($states) || [] === $states || !array_is_list($states)) {
            $fail('« states » doit donner la liste fermée des états de référence (au moins « default »).');
        }
        /** @var list<string> $states */
        $operations = [];
        foreach ((array) ($data['operations'] ?? []) as $operationId => $spec) {
            $operationId = (string) $operationId;
            if (!\is_array($spec) || !\is_string($spec['fs'] ?? null) || '' === $spec['fs']) {
                $fail(\sprintf('%s : chaque opération cite l\'exigence qui la justifie (« fs »).', $operationId));
            }
            $cells = [];
            foreach ((array) ($spec['cells'] ?? []) as $state => $byStatus) {
                $state = (string) $state;
                if (!\in_array($state, $states, true)) {
                    $fail(\sprintf('%s : l\'état « %s » n\'est pas déclaré dans « states ».', $operationId, $state));
                }
                $cells[$state] = [];
                foreach ((array) $byStatus as $status => $actors) {
                    if (!\is_int($status) || $status < 200 || $status > 499) {
                        $fail(\sprintf('%s / %s : « %s » n\'est pas un code de réponse.', $operationId, $state, (string) $status));
                    }
                    /** @var list<string> $actors */
                    $actors = array_values((array) $actors);
                    foreach (Actor::expand($actors) as $actor) {
                        if (isset($cells[$state][$actor])) {
                            $fail(\sprintf('%s / %s : l\'acteur %s reçoit deux résultats.', $operationId, $state, $actor));
                        }
                        $cells[$state][$actor] = $status;
                    }
                }
                $missing = array_diff(Actor::all(), array_keys($cells[$state]));
                if ([] !== $missing) {
                    $fail(\sprintf('%s / %s : case vide pour %s. Toute case vide est un échec (SECURITY §3).', $operationId, $state, implode(', ', $missing)));
                }
            }
            $missingStates = array_diff($states, array_keys($cells));
            if ([] !== $missingStates) {
                $fail(\sprintf('%s : aucun résultat pour l\'état « %s ».', $operationId, implode(' », « ', $missingStates)));
            }

            // Champs attendus : liste (tous états, tous acteurs autorisés) ou table par acteur / groupe.
            $fields = [];
            $declared = $spec['fields'] ?? [];
            if (\is_array($declared) && [] !== $declared) {
                $byActor = array_is_list($declared) ? ['@everyone' => $declared] : $declared;
                foreach ($byActor as $who => $list) {
                    foreach (Actor::expand([(string) $who]) as $actor) {
                        $fields[$actor] = array_values(array_map(strval(...), array_filter((array) $list, is_string(...))));
                    }
                }
            }

            $operations[$operationId] = [
                'fs' => $spec['fs'],
                'request' => \is_array($spec['request'] ?? null) ? $spec['request'] : [],
                'cells' => $cells,
                'fields' => ['*' => $fields],
                'effects' => false !== ($spec['checkNoEffect'] ?? true),
                'awaiting' => \is_string($spec['awaiting'] ?? null) ? $spec['awaiting'] : null,
            ];
        }

        /** @var array<string, array{fs: string, request: array<string, mixed>, cells: array<string, array<string, int>>, fields: array<string, array<string, list<string>>>, effects: bool, awaiting: ?string}> $typed */
        $typed = $operations;

        return new self($name, $states, $typed);
    }

    /**
     * @return list<string>|null champs exacts attendus pour cet acteur, ou nul si la réponse n'a pas de corps à comparer
     */
    public function fieldsFor(string $operationId, string $actor): ?array
    {
        return $this->operations[$operationId]['fields']['*'][$actor] ?? null;
    }
}
