<?php

declare(strict_types=1);

namespace App\Security\Http;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Erreur d'API portant un code stable (ARCHITECTURE §3.2), rendue en `application/problem+json`
 * par `ApiProblemListener` : `{type, title, status, detail, code, …données}`.
 *
 * Le client traduit le message à partir de `code` ; `detail` n'est qu'une aide au débogage et ne
 * contient jamais de donnée interne (SEC-18).
 */
final class ApiProblemException extends HttpException
{
    /**
     * @param array<string, mixed>  $data    données publiques jointes au corps (ex. liste de ce qui bloque)
     * @param array<string, string> $headers
     */
    public function __construct(
        int $status,
        public readonly string $problemCode,
        string $detail = '',
        public readonly array $data = [],
        array $headers = [],
    ) {
        parent::__construct($status, '' === $detail ? $problemCode : $detail, null, $headers);
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function conflict(string $code, string $detail = '', array $data = []): self
    {
        return new self(409, $code, $detail, $data);
    }

    public static function forbidden(string $code, string $detail = ''): self
    {
        return new self(403, $code, $detail);
    }

    public static function badRequest(string $code, string $detail = ''): self
    {
        return new self(400, $code, $detail);
    }

    public static function unauthorized(string $code, string $detail = ''): self
    {
        return new self(401, $code, $detail);
    }

    public static function tooManyRequests(int $retryAfterSeconds): self
    {
        $retryAfterSeconds = max(1, $retryAfterSeconds);

        return new self(429, 'rate_limited', 'Trop de tentatives, réessayez plus tard.', ['retryAfter' => $retryAfterSeconds], ['Retry-After' => (string) $retryAfterSeconds]);
    }
}
