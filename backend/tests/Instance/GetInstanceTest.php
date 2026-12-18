<?php

declare(strict_types=1);

namespace App\Tests\Instance;

use ApiPlatform\Symfony\Bundle\Test\ApiTestCase;

final class GetInstanceTest extends ApiTestCase
{
    protected static ?bool $alwaysBootKernel = true;

    public function testInstanceIsPublicAndDescribesTheInstance(): void
    {
        $response = self::createClient()->request('GET', '/api/instance', ['headers' => ['Accept' => 'application/ld+json']]);

        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('content-type', 'application/ld+json');
        self::assertSame(
            ['@context', '@id', '@type', 'name', 'version', 'minClientVersion', 'locales', 'demo', 'logo', 'registrationOpen', 'serviceWorker', 'contactEmail', 'demoAccounts', 'demoResetAt'],
            array_keys($response->toArray()),
        );
        self::assertJsonContains([
            '@id' => '/api/instance',
            '@type' => 'Instance',
            'name' => 'Conventionist',
            'locales' => ['fr', 'en'],
            'demo' => false,
            'logo' => null,
            'registrationOpen' => true,
            'serviceWorker' => 'on',
            'demoAccounts' => [],
            'demoResetAt' => null,
        ]);
        $version = $response->toArray()['version'];
        self::assertIsString($version);
        self::assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', $version);
    }

    public function testApiResponsesAreNeverStored(): void
    {
        self::createClient()->request('GET', '/api/instance');

        self::assertResponseHeaderSame('cache-control', 'no-store, private');
    }

    public function testOnlyJsonLdIsServed(): void
    {
        $client = self::createClient();

        $client->request('GET', '/api/instance', ['headers' => ['Accept' => 'text/html']]);
        self::assertResponseStatusCodeSame(406);

        $client->request('GET', '/api/instance.html');
        self::assertResponseStatusCodeSame(404);
    }

    public function testErrorsOutsideAnOperationAreProblemJson(): void
    {
        $response = self::createClient()->request('GET', '/api/does-not-exist');

        self::assertResponseStatusCodeSame(404);
        self::assertResponseHeaderSame('content-type', 'application/problem+json');
        self::assertSame(404, $response->toArray(false)['status']);
    }

    public function testPatchIsNotAvailable(): void
    {
        self::createClient()->request('PATCH', '/api/instance', [
            'headers' => ['Content-Type' => 'application/merge-patch+json'],
            'json' => [],
        ]);

        self::assertResponseStatusCodeSame(405);
    }
}
