<?php

declare(strict_types=1);

namespace App\Tests\Security;

use ApiPlatform\OpenApi\Factory\OpenApiFactoryInterface;
use ApiPlatform\OpenApi\Model\PathItem;
use App\Account\Invitation\Testing\SandboxInvitationType;
use App\Account\Session\Transport;
use App\Tests\Security\Matrix\Actor;
use App\Tests\Security\Matrix\DatabaseSnapshot;
use App\Tests\Security\Matrix\FieldPaths;
use App\Tests\Security\Matrix\MatrixFile;
use App\Tests\Security\Matrix\OperationCatalog;
use App\Tests\Security\Tooling\ApiTestCase;
use App\Tests\Security\Tooling\Services;
use App\Tests\Security\Tooling\UploadFixtures;
use App\Tests\Security\World\MatrixWorld;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Yaml\Yaml;

/**
 * Exécuteur de la matrice de droits (docs/SECURITY.md §3) : `make test-matrix`.
 * Format des fichiers et mode d'emploi : `tests/Security/matrix/README.md`.
 */
#[Group('matrix')]
final class MatrixTest extends ApiTestCase
{
    private const array PROBLEM_KEYS = ['type', 'title', 'status', 'detail', 'code'];
    private const array REFUSALS = [401, 403, 404];
    private const array INVALID_BODY = ['__matrix_invalid__' => ['x' => 1]];

    /**
     * Une case = une opération dans un état de référence, exercée par **tous** les acteurs.
     */
    #[DataProvider('cells')]
    public function testCell(string $resource, string $operationId, string $state): void
    {
        $file = MatrixFile::all()[$resource];
        $spec = $file->operations[$operationId];
        $operation = new OperationCatalog(static::getContainer())->get($operationId);
        if (null !== $spec['awaiting']) {
            self::markTestIncomplete(\sprintf('%s : case non exécutée — %s', $operationId, $spec['awaiting']));
        }
        self::assertTrue($operation['implemented'], \sprintf('%s est encore une opération 501 du contrat : retirez-la de matrix/%s.yaml ou implémentez-la.', $operationId, $resource));

        $world = MatrixWorld::build($this->api, static::getContainer());
        $world->applyState($resource, $state);
        $connection = $this->api->em()->getConnection();
        $before = DatabaseSnapshot::take($connection);
        $unsafe = !\in_array($operation['method'], ['GET', 'HEAD'], true);
        $failures = [];

        foreach (Actor::all() as $actor) {
            $expected = $spec['cells'][$state][$actor];
            // Les deux transports : l'application pour tous, le site sur un échantillon stable.
            $transports = [Transport::App];
            if (0 === crc32($operationId.$actor) % 4) {
                $transports[] = Transport::Web;
            }

            foreach ($transports as $transport) {
                $label = \sprintf('%s [%s, %s]', $actor, $state, $transport->value);
                $this->isolated(function () use ($world, $operation, $spec, $actor, $transport, $expected, $file, $operationId, $before, $label, &$failures): void {
                    $mails = \count($this->emails());
                    $files = $this->storedFiles();
                    $response = $this->send($world, $operation, $spec['request'], $actor, $transport);
                    $status = $response->getStatusCode();
                    if ($status !== $expected) {
                        $failures[] = \sprintf('%s : %d attendu, %d reçu — %s', $label, $expected, $status, substr((string) $response->getContent(), 0, 300));

                        return;
                    }

                    if (\in_array($status, self::REFUSALS, true)) {
                        $extra = array_diff(array_keys($this->api->isJson() ? $this->api->json() : []), self::PROBLEM_KEYS);
                        if ([] !== $extra) {
                            $failures[] = \sprintf('%s : le refus expose des données (%s).', $label, implode(', ', $extra));
                        }
                        if ($spec['effects']) {
                            $changed = DatabaseSnapshot::changedTables($before, DatabaseSnapshot::take($this->api->em()->getConnection()));
                            if ([] !== $changed) {
                                $failures[] = \sprintf('%s : requête refusée mais écriture en base (%s).', $label, implode(', ', $changed));
                            }
                        }
                        if (\count($this->emails()) !== $mails) {
                            $failures[] = \sprintf('%s : requête refusée mais e-mail émis.', $label);
                        }
                        if ($this->storedFiles() !== $files) {
                            $failures[] = \sprintf('%s : requête refusée mais fichier créé.', $label);
                        }

                        return;
                    }

                    // Réponse binaire (image, PDF, CSV) : aucun champ à comparer.
                    $body = $this->api->isJson() ? $this->api->json() : [];
                    $fields = $file->fieldsFor($operationId, $actor);
                    if ($status >= 200 && $status < 300 && [] !== $body) {
                        if (null === $fields) {
                            $failures[] = \sprintf('%s : la réponse a un corps mais matrix/%s.yaml ne donne pas la liste de ses champs (« fields »). Champs reçus : %s', $label, $file->resource, implode(', ', FieldPaths::of($body)));

                            return;
                        }
                        $diff = FieldPaths::diff($body, $fields);
                        if ([] !== $diff['unexpected'] || [] !== $diff['missing']) {
                            $failures[] = \sprintf('%s : champs en trop [%s], champs manquants [%s].', $label, implode(', ', $diff['unexpected']), implode(', ', $diff['missing']));
                        }
                    }
                });

                // SEC-02 : une charge invalide donne le même refus, jamais 422.
                if ($unsafe && !$operation['multipart'] && \in_array($expected, self::REFUSALS, true)) {
                    $this->isolated(function () use ($world, $operation, $spec, $actor, $transport, $expected, $label, &$failures): void {
                        // La cible reste valide (corps de la ligne), un champ inconnu rend la charge invalide.
                        $request = $spec['request'];
                        $request['body'] = (array) ($request['body'] ?? []) + self::INVALID_BODY;
                        $variants = [];
                        foreach ((array) ($request['actors'] ?? []) as $name => $override) {
                            $override = (array) $override;
                            if (isset($override['body'])) {
                                $override['body'] = (array) $override['body'] + self::INVALID_BODY;
                            }
                            $variants[$name] = $override;
                        }
                        $request['actors'] = $variants;
                        $status = $this->send($world, $operation, $request, $actor, $transport)->getStatusCode();
                        if ($status !== $expected) {
                            $failures[] = \sprintf('%s : avec une charge invalide, %d attendu (même refus), %d reçu.', $label, $expected, $status);
                        }
                    });
                }
            }
        }

        if ($unsafe) {
            array_push($failures, ...$this->csrfFailures($world, $operation, $spec, $state, $before));
        }

        self::assertSame([], $failures, \sprintf("%s (%s) — exigence %s :\n - %s", $operationId, $operation['method'].' '.$operation['path'], $spec['fs'], implode("\n - ", $failures)));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function cells(): iterable
    {
        foreach (MatrixFile::all() as $resource => $file) {
            foreach ($file->operations as $operationId => $spec) {
                foreach (array_keys($spec['cells']) as $state) {
                    yield $resource.' / '.$operationId.' / '.$state => [$resource, $operationId, $state];
                }
            }
        }
    }

    /**
     * Couverture : chaque couple (route, méthode) de la table de routage **complète** figure dans
     * la matrice, dans la liste fermée des routes publiques justifiées (`_public-routes.yaml`), ou
     * est une opération du contrat encore non implémentée (501) — celles-ci sont détectées
     * automatiquement et listées dans `var/matrix/not-implemented.txt`.
     */
    public function testEveryRouteIsInTheMatrixOrJustified(): void
    {
        if ('' !== trim((string) getenv('MATRIX_RESOURCES'))) {
            self::markTestSkipped('Couverture complète non vérifiée quand RESOURCE limite la matrice.');
        }

        $catalog = new OperationCatalog(static::getContainer());
        $router = Services::get(static::getContainer(), RouterInterface::class, 'router');
        $public = Yaml::parseFile(MatrixFile::directory().'/_public-routes.yaml');
        self::assertIsArray($public);
        /** @var array<string, string> $publicRoutes */
        $publicRoutes = $public['routes'];

        $covered = [];
        foreach (MatrixFile::all(false) as $resource => $file) {
            foreach (array_keys($file->operations) as $operationId) {
                self::assertArrayNotHasKey($operationId, $covered, \sprintf('%s figure dans deux fichiers de matrice.', $operationId));
                $covered[$operationId] = $resource;
            }
        }

        $missing = [];
        $notImplemented = [];
        $usedPublic = [];
        foreach ($router->getRouteCollection() as $name => $route) {
            $operation = $catalog->byRoute($name);
            if (null !== $operation) {
                $line = \sprintf('%s %s (%s)', $operation['method'], $operation['path'], $operation['operationId']);
                if (!$operation['implemented']) {
                    $notImplemented[] = $line;
                    if (isset($covered[$operation['operationId']])) {
                        $missing[] = $line.' : encore 501, mais présente dans matrix/'.$covered[$operation['operationId']].'.yaml';
                    }
                } elseif (!isset($covered[$operation['operationId']])) {
                    $missing[] = $line.' : implémentée, absente de la matrice';
                }
                unset($covered[$operation['operationId']]);
                continue;
            }

            // Opération « NotExposed » qu'API Platform ajoute aux ressources sans lecture d'élément
            // (pour fabriquer leurs IRI) : son contrôleur répond toujours 404, elle n'expose rien.
            if ('api_platform.action.not_exposed' === $route->getDefault('_controller')) {
                continue;
            }

            $pattern = array_find(array_keys($publicRoutes), static fn (string $p): bool => fnmatch($p, $name, \FNM_NOESCAPE));
            if (null === $pattern) {
                $missing[] = \sprintf('%s %s (route « %s ») : ni opération d\'API, ni route publique justifiée', implode('|', $route->getMethods()) ?: 'ANY', $route->getPath(), $name);
            } else {
                $usedPublic[$pattern] = true;
            }
        }

        sort($notImplemented);
        $dir = static::getContainer()->getParameter('kernel.project_dir').'/var/matrix';
        @mkdir($dir, 0o777, true);
        file_put_contents($dir.'/not-implemented.txt', implode("\n", $notImplemented)."\n");

        self::assertSame([], array_keys($covered), 'Opérations de la matrice sans route : '.implode(', ', array_keys($covered)));
        self::assertSame([], array_values(array_diff(array_keys($publicRoutes), array_keys($usedPublic))), 'Routes publiques listées mais absentes du routeur (liste fermée : retirez-les).');
        self::assertSame([], $missing, "Routes hors matrice :\n - ".implode("\n - ", $missing));
    }

    /**
     * L'OpenAPI et le routeur décrivent le même ensemble d'opérations d'API.
     */
    public function testOpenApiAndRouterDescribeTheSameOperations(): void
    {
        $factory = Services::get(static::getContainer(), OpenApiFactoryInterface::class, 'api_platform.openapi.factory');
        $documented = [];
        foreach ($factory()->getPaths()->getPaths() as $path => $item) {
            \assert($item instanceof PathItem);
            foreach (['GET', 'POST', 'PUT', 'DELETE', 'PATCH'] as $method) {
                $operation = match ($method) {
                    'GET' => $item->getGet(),
                    'POST' => $item->getPost(),
                    'PUT' => $item->getPut(),
                    'DELETE' => $item->getDelete(),
                    'PATCH' => $item->getPatch(),
                };
                if (null !== $operation) {
                    $documented[] = $method.' '.$path;
                }
            }
        }

        $routed = [];
        foreach (new OperationCatalog(static::getContainer())->all() as $operation) {
            $routed[] = $operation['method'].' '.$operation['path'];
        }
        sort($documented);
        sort($routed);

        self::assertSame($routed, $documented);
    }

    /**
     * Exécute une requête d'essai dans un point de reprise annulé ensuite.
     */
    private function isolated(callable $case): void
    {
        $connection = $this->api->em()->getConnection();
        $connection->executeStatement('SAVEPOINT matrix_cell');
        SandboxInvitationType::resetState();
        try {
            $case();
        } finally {
            $connection->executeStatement('ROLLBACK TO SAVEPOINT matrix_cell');
            $connection->executeStatement('RELEASE SAVEPOINT matrix_cell');
            $this->api->em()->clear();
        }
    }

    /**
     * @param array{method: string, path: string, multipart: bool, binary?: bool} $operation
     * @param array<string, mixed>                                                $request
     * @param array<string, string|null>                                          $headers
     */
    private function send(MatrixWorld $world, array $operation, array $request, string $actor, Transport $transport, array $headers = []): \Symfony\Component\HttpFoundation\Response
    {
        $request = (array) (((array) ($request['actors'] ?? []))[$actor] ?? []) + $request;

        /** @var array<string, mixed> $params */
        $params = (array) ($request['params'] ?? []);
        $path = (string) preg_replace_callback('/\{(\w+)\}/', function (array $m) use ($params, $world, $operation): string {
            if (!\array_key_exists($m[1], $params)) {
                throw new \LogicException(\sprintf('%s : « request.params.%s » manque dans le fichier de matrice.', $operation['path'], $m[1]));
            }

            $value = $this->resolve($world, $params[$m[1]]);

            return rawurlencode(\is_scalar($value) ? (string) $value : '');
        }, $operation['path']);
        $query = $this->resolve($world, $request['query'] ?? []);
        if (\is_array($query) && [] !== $query) {
            $path .= '?'.http_build_query($query);
        }
        /** @var array<string, mixed> $body */
        $body = (array) $this->resolve($world, $request['body'] ?? []);
        $files = [];
        if ($operation['multipart']) {
            $headers += ['Content-Type' => 'multipart/form-data; boundary=matrix'];
            // « request.files: { file: 'png:16x16' } » : fichiers joints, fabriqués par UploadFixtures.
            foreach ((array) ($request['files'] ?? []) as $field => $spec) {
                $files[(string) $field] = UploadFixtures::file(\is_string($spec) ? $spec : '');
            }
        }
        if ($operation['binary'] ?? false) {
            // Sortie non JSON (image, PDF, CSV) : le client accepte le type servi par l'opération.
            $headers += ['Accept' => '*/*'];
        }

        return $this->api->withToken($world->token($actor, $transport), $transport)->request($operation['method'], $path, $body, $headers, $files);
    }

    private function resolve(MatrixWorld $world, mixed $value): mixed
    {
        if (\is_string($value) && str_starts_with($value, '@')) {
            return $world->scalar(substr($value, 1));
        }
        if (\is_array($value)) {
            return array_map(fn (mixed $v): mixed => $this->resolve($world, $v), $value);
        }

        return $value;
    }

    /**
     * Cas CSRF (SEC-13) sur chaque opération d'écriture, joués par un acteur autorisé : cookie sans
     * `Origin`, mauvaise origine, sans en-tête applicatif, cookie + `Bearer`. Aucun ne doit agir.
     *
     * @param array{method: string, path: string, multipart: bool, operationId: string}      $operation
     * @param array{request: array<string, mixed>, cells: array<string, array<string, int>>} $spec
     * @param array<string, string>                                                          $before
     *
     * @return list<string>
     */
    private function csrfFailures(MatrixWorld $world, array $operation, array $spec, string $state, array $before): array
    {
        $actor = array_find(Actor::all(), static fn (string $a): bool => $spec['cells'][$state][$a] >= 200 && $spec['cells'][$state][$a] < 300 && null !== $world->token($a, Transport::Web));
        if (null === $actor) {
            return [];
        }

        $cases = [
            'cookie sans Origin' => [['Origin' => null], 403],
            'cookie, mauvaise origine' => [['Origin' => 'https://evil.example'], 403],
            'cookie sans en-tête applicatif' => [['X-Conventionist-Client' => null], 403],
            'cookie + Bearer' => [['Authorization' => 'Bearer '.$world->token($actor, Transport::App)], 400],
        ];
        $failures = [];
        foreach ($cases as $name => [$headers, $expected]) {
            $this->isolated(function () use ($world, $operation, $spec, $actor, $headers, $expected, $name, $before, &$failures): void {
                $mails = \count($this->emails());
                $status = $this->send($world, $operation, $spec['request'], $actor, Transport::Web, $headers)->getStatusCode();
                if ($status !== $expected) {
                    $failures[] = \sprintf('CSRF (%s, acteur %s) : %d attendu, %d reçu.', $name, $actor, $expected, $status);
                }
                $changed = DatabaseSnapshot::changedTables($before, DatabaseSnapshot::take($this->api->em()->getConnection()));
                if ([] !== $changed || \count($this->emails()) !== $mails) {
                    $failures[] = \sprintf('CSRF (%s, acteur %s) : la requête rejetée a eu un effet (%s).', $name, $actor, implode(', ', $changed) ?: 'e-mail');
                }
            });
        }

        return $failures;
    }

    /**
     * @return list<string> fichiers présents dans le dossier des fichiers envoyés
     */
    private function storedFiles(): array
    {
        $dir = self::storageDirectory();
        if (!is_dir($dir)) {
            return [];
        }
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
            \assert($file instanceof \SplFileInfo);
            $files[] = $file->getPathname();
        }
        sort($files);

        return $files;
    }
}
