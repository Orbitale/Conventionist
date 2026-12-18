<?php

declare(strict_types=1);

namespace App\State\Common;

use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\OpenApi\Model\Operation as OpenApiOperation;
use App\Security\Http\ApiProblemException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Uid\Uuid;

/**
 * Lecture des métadonnées d'une opération par les providers et processors de domaine, qui servent
 * plusieurs opérations d'une même ressource : ils se repèrent à l'`operationId` du contrat.
 */
final class Operations
{
    public static function id(Operation $operation): string
    {
        $openapi = $operation instanceof HttpOperation ? $operation->getOpenapi() : null;
        $id = $openapi instanceof OpenApiOperation ? $openapi->getOperationId() : null;

        return $id ?? throw new \LogicException(\sprintf('L\'opération « %s » n\'a pas d\'operationId.', (string) $operation->getName()));
    }

    public static function method(Operation $operation): string
    {
        return $operation instanceof HttpOperation ? $operation->getMethod() : 'GET';
    }

    /**
     * Identifiant d'une variable d'URI, ou nul s'il est absent ou mal formé (l'opération répond 404).
     *
     * @param array<string, mixed> $uriVariables
     */
    public static function uuid(array $uriVariables, string $name = 'id'): ?Uuid
    {
        $value = $uriVariables[$name] ?? null;
        if ($value instanceof Uuid) {
            return $value;
        }

        return \is_string($value) && Uuid::isValid($value) ? Uuid::fromString($value) : null;
    }

    /**
     * @param array<string, mixed> $context
     */
    public static function request(array $context): Request
    {
        $request = $context['request'] ?? null;
        \assert($request instanceof Request);

        return $request;
    }

    /**
     * Paramètre de requête booléen déclaré par l'opération (`dryRun`, `all`) ; absent : faux. Une
     * valeur illisible est refusée (400) : un `dryRun` mal écrit ne doit jamais devenir une écriture.
     *
     * @param array<string, mixed> $context
     */
    public static function flag(array $context, string $name): bool
    {
        $value = self::request($context)->query->get($name);
        if (null === $value) {
            return false;
        }

        return filter_var($value, \FILTER_VALIDATE_BOOL, \FILTER_NULL_ON_FAILURE)
            ?? throw ApiProblemException::badRequest('invalid_parameter', \sprintf('Le paramètre « %s » attend true ou false.', $name));
    }
}
