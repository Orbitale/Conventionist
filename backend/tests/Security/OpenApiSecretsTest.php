<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Tests\Security\Tooling\ApiTestCase;

/**
 * Le document OpenAPI se génère, et **seule la connexion** rend un jeton de session dans un corps
 * de réponse (SEC-11) : le contrat du client d'application en dépend.
 */
final class OpenApiSecretsTest extends ApiTestCase
{
    /** Champs sensibles admis, par opération : jeton de connexion, secret TOTP à l'activation, mot de passe public des comptes de démonstration. */
    private const array ALLOWED = [
        'login' => ['token'],
        'setupTotp' => ['secret'],
        'enableTotp' => ['secret'],
        'getInstance' => ['password'],
    ];

    public function testOnlyLoginReturnsASessionToken(): void
    {
        $this->api->anonymous()->request('GET', '/api/docs', [], ['Accept' => 'application/vnd.openapi+json']);
        self::assertStatus(200, $this->api);
        $document = $this->api->json();
        self::assertIsArray($document['paths']);
        self::assertGreaterThan(200, \count($document['paths']));

        $found = [];
        foreach ($document['paths'] as $item) {
            foreach ((array) $item as $operation) {
                if (!\is_array($operation) || !\is_array($operation['responses'] ?? null)) {
                    continue;
                }
                $sensitive = [];
                foreach ($operation['responses'] as $status => $response) {
                    if (!str_starts_with((string) $status, '2') || !\is_array($response)) {
                        continue;
                    }
                    foreach ((array) ($response['content'] ?? []) as $content) {
                        $schema = \is_array($content) ? ($content['schema'] ?? []) : [];
                        foreach (self::properties($document, \is_array($schema) ? $schema : [], []) as $property) {
                            if (str_contains(strtolower($property), 'token') || \in_array(strtolower($property), ['secret', 'password', 'bearer'], true)) {
                                $sensitive[$property] = true;
                            }
                        }
                    }
                }
                if ([] !== $sensitive) {
                    $names = array_keys($sensitive);
                    sort($names);
                    $operationId = $operation['operationId'] ?? '?';
                    $found[\is_string($operationId) ? $operationId : '?'] = $names;
                }
            }
        }
        ksort($found);
        $allowed = self::ALLOWED;
        ksort($allowed);

        self::assertSame($allowed, $found);
    }

    /**
     * @param array<mixed>        $document
     * @param array<mixed>        $schema
     * @param array<string, true> $seen
     *
     * @return list<string> noms de toutes les propriétés du schéma, récursivement
     */
    private static function properties(array $document, array $schema, array $seen): array
    {
        if (\is_string($schema['$ref'] ?? null)) {
            $name = basename($schema['$ref']);
            $schemas = \is_array($document['components'] ?? null) ? ($document['components']['schemas'] ?? []) : [];
            if (isset($seen[$name]) || !\is_array($schemas) || !\is_array($schemas[$name] ?? null)) {
                return [];
            }

            return self::properties($document, $schemas[$name], $seen + [$name => true]);
        }

        $names = [];
        foreach (['allOf', 'anyOf', 'oneOf'] as $keyword) {
            foreach ((array) ($schema[$keyword] ?? []) as $part) {
                if (\is_array($part)) {
                    array_push($names, ...self::properties($document, $part, $seen));
                }
            }
        }
        foreach ((array) ($schema['properties'] ?? []) as $name => $property) {
            $names[] = (string) $name;
            if (\is_array($property)) {
                array_push($names, ...self::properties($document, $property, $seen));
            }
        }
        if (\is_array($schema['items'] ?? null)) {
            array_push($names, ...self::properties($document, $schema['items'], $seen));
        }

        return $names;
    }
}
