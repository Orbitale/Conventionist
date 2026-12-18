<?php

declare(strict_types=1);

namespace App\Security\Http;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Fabrique unique des réponses d'erreur `application/problem+json` de la couche de sécurité.
 */
final class ProblemResponse
{
    /**
     * @param array<string, mixed>  $data
     * @param array<string, string> $headers
     */
    public static function create(int $status, string $code, string $detail = '', array $data = [], array $headers = []): JsonResponse
    {
        $body = [
            'type' => '/errors/'.$code,
            'title' => Response::$statusTexts[$status] ?? 'Error',
            'status' => $status,
            'detail' => '' === $detail ? $code : $detail,
            'code' => $code,
        ] + $data;

        $response = new JsonResponse($body, $status, $headers);
        $response->headers->set('Content-Type', 'application/problem+json');

        return $response;
    }

    public static function fromException(ApiProblemException $exception): JsonResponse
    {
        /** @var array<string, string> $headers */
        $headers = $exception->getHeaders();

        return self::create($exception->getStatusCode(), $exception->problemCode, $exception->getMessage(), $exception->data, $headers);
    }
}
