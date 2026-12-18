<?php

declare(strict_types=1);

namespace App\Tests\Security\Review;

use App\Tests\Concurrency\ConcurrentTask;
use App\Tests\Security\Tooling\Services;
use Psr\Container\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Une requête d'API complète (voters compris) dans un processus parallèle : `method`, `uri`, `token`
 * (Bearer, facultatif), `body` (JSON). Rend le statut et le code d'erreur ; `refused` si ≥ 400.
 */
final class HttpTask implements ConcurrentTask
{
    public function run(ContainerInterface $container, array $arguments): array
    {
        $kernel = Services::get($container, HttpKernelInterface::class, 'http_kernel');
        $server = ['HTTP_ACCEPT' => 'application/ld+json', 'CONTENT_TYPE' => 'application/json', 'HTTP_X_CONVENTIONIST_CLIENT' => 'app', 'REMOTE_ADDR' => (string) ($arguments['ip'] ?? '127.0.0.1')];
        if (null !== ($arguments['token'] ?? null)) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer '.$arguments['token'];
        }
        $request = Request::create((string) $arguments['uri'], (string) $arguments['method'], server: $server, content: (string) ($arguments['body'] ?? '{}'));
        $response = $kernel->handle($request);
        $json = json_decode((string) $response->getContent(), true);
        $code = \is_array($json) && \is_string($json['code'] ?? null) ? $json['code'] : null;
        $result = ['status' => $response->getStatusCode(), 'code' => $code];
        if ($response->getStatusCode() >= 400) {
            $result['refused'] = $code ?? (string) $response->getStatusCode();
        }

        return $result;
    }
}
