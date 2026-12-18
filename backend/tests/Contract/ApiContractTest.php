<?php

declare(strict_types=1);

namespace App\Tests\Contract;

use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\OpenApi\Model\Operation as OpenApiOperation;
use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;
use App\ApiResource\Common\Access;
use App\State\NotImplemented\NotImplementedProcessor;
use App\State\NotImplemented\NotImplementedProvider;

/**
 * Contrat d'API (chantier CM, docs/API-CONTRACT.md) : vérifications statiques sur l'OpenAPI et sur
 * les métadonnées, puis appel de chaque opération encore branchée sur le provider ou le processor
 * « non implémenté ».
 */
final class ApiContractTest extends ApiTestCase
{
    protected static ?bool $alwaysBootKernel = true;

    /** Noms réservés aux représentations « gestionnaire » (SEC-05, annexe B). */
    private const array RESERVED = ['email', 'phone', 'internalNotes'];

    /**
     * Champs de contact admis hors audience « gestionnaire » : l'e-mail de contact public d'un
     * évènement (EVT-04) et les coordonnées de la personne elle-même (annexe B, colonne « soi »).
     */
    private const array ALLOWED_CONTACT_FIELDS = ['contactEmail', 'ownEmail', 'ownPhone'];

    /**
     * Seule exception : les coordonnées d'un bénévole lues par un responsable d'équipe sous les
     * conditions de BENO-09 (annexe B), opération dédiée et journalisée.
     */
    private const array CONTACT_OPERATIONS = ['getVolunteerContact'];

    /** Corps minimal valide des opérations publiques sans variable d'URI (jeton dans le corps). */
    private const array PUBLIC_BODIES = [
        'viewRegistrationByLink' => ['token' => self::TOKEN],
        'confirmRegistrationByLink' => ['token' => self::TOKEN],
        'updateRegistrationByLink' => ['token' => self::TOKEN, 'name' => 'Camille', 'partySize' => 2],
        'cancelRegistrationByLink' => ['token' => self::TOKEN],
        'recoverRegistrationLinks' => ['email' => 'camille@demo.invalid'],
        'viewVolunteeringByLink' => ['token' => self::TOKEN],
        'confirmVolunteeringByLink' => ['token' => self::TOKEN],
        'updateVolunteeringByLink' => ['token' => self::TOKEN, 'name' => 'Camille'],
        'addShiftWishByLink' => ['token' => self::TOKEN, 'wish' => ['postId' => self::UUID]],
        'withdrawShiftWishByLink' => ['token' => self::TOKEN, 'targetId' => self::UUID],
        'resignShiftAssignmentByLink' => ['token' => self::TOKEN, 'targetId' => self::UUID],
        'withdrawVolunteeringByLink' => ['token' => self::TOKEN],
        'requestVolunteerDeletionByLink' => ['token' => self::TOKEN],
    ];

    private const string DOMAINS = 'Common|Venue|Event|Schedule|Activity|Proposal|Registration|Volunteer|Badge';
    private const string TOKEN = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string UUID = '019412f0-0000-7000-8000-000000000001';

    public function testEveryOperationHasAUniqueOperationId(): void
    {
        $seen = [];
        $count = 0;
        foreach ($this->openApiOperations() as [$method, $path, $operation]) {
            $id = $operation['operationId'] ?? null;
            self::assertIsString($id, \sprintf('%s %s n\'a pas d\'operationId.', $method, $path));
            self::assertMatchesRegularExpression('/^[a-z][A-Za-z0-9]+$/', $id, \sprintf('%s %s : operationId illisible.', $method, $path));
            self::assertArrayNotHasKey($id, $seen, \sprintf('operationId « %s » en double : %s %s et %s.', $id, $method, $path, $seen[$id] ?? ''));
            $seen[$id] = $method.' '.$path;
            ++$count;
        }

        self::assertGreaterThan(200, $count);
    }

    public function testEveryDeclaredOperationIsDescribedByTheOpenApi(): void
    {
        $documented = [];
        foreach ($this->openApiOperations() as [, , $operation]) {
            if (\is_string($operation['operationId'] ?? null)) {
                $documented[$operation['operationId']] = true;
            }
        }

        foreach ($this->contractOperations() as $id => $operation) {
            self::assertArrayHasKey($id, $documented, \sprintf('L\'opération « %s » (%s) est absente de l\'OpenAPI.', $id, $operation->getUriTemplate()));
        }
    }

    /**
     * SEC-05 : aucune classe de sortie d'une opération non-gestionnaire ne contient `email`,
     * `phone` ni `internalNotes`, à aucune profondeur.
     */
    public function testNoContactDataLeavesAManagerRepresentation(): void
    {
        $document = $this->openApi();
        $audiences = [];
        foreach ($this->contractOperations() as $id => $operation) {
            $audiences[$id] = $this->isManagerRule((string) $operation->getSecurity());
        }

        $checked = 0;
        foreach ($this->openApiOperations() as [$method, $path, $operation]) {
            $id = $operation['operationId'] ?? null;
            if (!\is_string($id) || !\array_key_exists($id, $audiences) || $audiences[$id] || \in_array($id, self::CONTACT_OPERATIONS, true)) {
                continue;
            }

            $properties = [];
            $responses = $operation['responses'] ?? [];
            self::assertIsArray($responses);
            foreach ($responses as $status => $response) {
                if (!str_starts_with((string) $status, '2') || !\is_array($response)) {
                    continue;
                }
                $visited = [];
                $this->collectProperties($document, $response['content'] ?? [], $properties, $visited);
            }

            foreach (array_keys($properties) as $property) {
                self::assertNotContains($property, self::RESERVED, \sprintf('%s %s (%s) : la sortie d\'une opération non-gestionnaire contient « %s ».', $method, $path, $id, $property));
                if (1 === preg_match('/e-?mail|phone|internalnotes/i', $property)) {
                    self::assertContains($property, self::ALLOWED_CONTACT_FIELDS, \sprintf('%s %s (%s) : champ de contact « %s » non prévu par l\'annexe B.', $method, $path, $id, $property));
                }
            }
            ++$checked;
        }

        self::assertGreaterThan(100, $checked);
    }

    /**
     * Les opérations de coordonnées admises hors audience « gestionnaire » existent bien et restent
     * une liste fermée.
     */
    public function testContactExceptionsAreDeclared(): void
    {
        $operations = $this->contractOperations();
        foreach (self::CONTACT_OPERATIONS as $id) {
            self::assertArrayHasKey($id, $operations);
            self::assertSame(Access::VOLUNTEER_CONTACT_READ, $operations[$id]->getSecurity());
        }
    }

    /**
     * Chaque opération encore « non implémentée » répond 501 (problem+json) ou un code d'accès,
     * jamais 500 ; et jamais 2xx.
     */
    public function testEveryNotImplementedOperationAnswers501OrAnAccessCode(): void
    {
        $client = self::createClient();
        $failures = [];
        $called = 0;

        foreach ($this->contractOperations() as $id => $operation) {
            if (NotImplementedProvider::class !== $operation->getProvider() && NotImplementedProcessor::class !== $operation->getProcessor()) {
                continue;
            }

            $template = (string) $operation->getUriTemplate();
            $path = '/api'.preg_replace_callback('/\{(\w+)\}/', static fn (array $m): string => 'slug' === $m[1] ? 'inconnu' : self::UUID, $template);
            $query = [];
            foreach ($operation->getParameters() ?? [] as $parameter) {
                $key = $parameter->getKey();
                if (true === $parameter->getRequired() && \is_string($key)) {
                    $schema = $parameter->getSchema() ?? [];
                    $enum = $schema['enum'] ?? null;
                    $query[$key] = \is_array($enum) ? $enum[0] : ('date' === ($schema['format'] ?? null) ? '2027-03-27' : 'x');
                }
            }

            $method = $operation->getMethod();
            $options = ['headers' => ['Accept' => '*/*', 'X-Conventionist-Client' => 'app'], 'query' => $query];
            $public = Access::PUBLIC === $operation->getSecurity();
            $hasBody = \in_array($method, ['POST', 'PUT'], true);
            if ($hasBody) {
                $options['json'] = self::PUBLIC_BODIES[$id] ?? new \stdClass();
            }

            $status = $client->request($method, $path, $options)->getStatusCode();
            ++$called;

            // Opération publique à corps, sans variable d'URI : rien n'est lu avant la validation.
            // Le corps minimal valide de PUBLIC_BODIES doit mener au 501.
            $expected = $public && $hasBody && !str_contains($template, '{') ? [501] : [501, 401, 403, 404];
            if (!\in_array($status, $expected, true)) {
                $failures[] = \sprintf('%s %s (%s) → %d', $method, $path, $id, $status);
            }
        }

        self::assertSame([], $failures, 'Opérations ne répondant ni 501 ni un code d\'accès.');
        self::assertGreaterThan(0, $called);
    }

    /**
     * Opérations du contrat CM : celles des domaines de `DOMAINS`, dont la règle d'accès est une
     * constante de `Access`. Les opérations de comptes et d'instance (chantier C1) ont leurs
     * propres tests.
     *
     * @return array<string, HttpOperation>
     */
    private function contractOperations(): array
    {
        $rules = new \ReflectionClass(Access::class)->getConstants();
        $container = self::getContainer();
        $names = $container->get('api_platform.metadata.resource.name_collection_factory');
        $metadata = $container->get('api_platform.metadata.resource.metadata_collection_factory');

        $operations = [];
        foreach ($names->create() as $resourceClass) {
            if (1 !== preg_match('/^App\\\\ApiResource\\\\('.self::DOMAINS.')\\\\/', $resourceClass)) {
                continue;
            }
            foreach ($metadata->create($resourceClass) as $resource) {
                foreach ($resource->getOperations() ?? [] as $operation) {
                    $openApi = $operation->getOpenapi();
                    $id = $openApi instanceof OpenApiOperation ? $openApi->getOperationId() : null;
                    if (null === $id) {
                        continue;
                    }
                    self::assertContains($operation->getSecurity(), $rules, \sprintf('%s : la règle d\'accès n\'est pas une constante de Access.', $id));
                    self::assertNotSame(Access::DENY, $operation->getSecurity());
                    $operations[$id] = $operation;
                }
            }
        }

        self::assertGreaterThan(200, \count($operations));

        return $operations;
    }

    private function isManagerRule(string $rule): bool
    {
        return 1 === preg_match("/^is_granted\\('([A-Z_]+)'/", $rule, $m) && \in_array($m[1], Access::MANAGER, true);
    }

    /**
     * @return array<mixed>
     */
    private function openApi(): array
    {
        $response = self::createClient()->request('GET', '/api/docs', ['headers' => ['Accept' => 'application/vnd.openapi+json']]);
        self::assertResponseIsSuccessful();

        return $response->toArray();
    }

    /**
     * @return iterable<array{string, string, array<mixed>}>
     */
    private function openApiOperations(): iterable
    {
        $paths = $this->openApi()['paths'] ?? [];
        self::assertIsArray($paths);
        foreach ($paths as $path => $item) {
            self::assertIsArray($item);
            foreach ($item as $method => $operation) {
                if (\in_array($method, ['get', 'post', 'put', 'delete', 'patch'], true) && \is_array($operation)) {
                    /* @var array<string, mixed> $operation */
                    yield [strtoupper($method), (string) $path, $operation];
                }
            }
        }
    }

    /**
     * Parcourt un schéma (références, compositions, tableaux, objets imbriqués) et relève les noms
     * de propriété.
     *
     * @param array<mixed>        $document
     * @param array<string, true> $properties
     * @param array<string, true> $visited
     */
    private function collectProperties(array $document, mixed $node, array &$properties, array &$visited): void
    {
        if (!\is_array($node)) {
            return;
        }

        $ref = $node['$ref'] ?? null;
        if (\is_string($ref)) {
            if (isset($visited[$ref])) {
                return;
            }
            $visited[$ref] = true;
            $target = $document;
            foreach (\array_slice(explode('/', $ref), 1) as $segment) {
                $target = \is_array($target) ? ($target[$segment] ?? null) : null;
            }
            $this->collectProperties($document, $target, $properties, $visited);
        }

        $own = $node['properties'] ?? null;
        if (\is_array($own)) {
            foreach ($own as $name => $schema) {
                $properties[(string) $name] = true;
                $this->collectProperties($document, $schema, $properties, $visited);
            }
        }

        foreach ($node as $key => $child) {
            if ('properties' !== $key && '$ref' !== $key) {
                $this->collectProperties($document, $child, $properties, $visited);
            }
        }
    }
}
