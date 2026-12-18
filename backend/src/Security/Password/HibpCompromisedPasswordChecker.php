<?php

declare(strict_types=1);

namespace App\Security\Password;

use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\WhenNot;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Requête par préfixe d'empreinte (k-anonymat) : seuls les 5 premiers caractères de l'empreinte
 * SHA-1 quittent le serveur. Délai de 2 s ; en cas d'échec, `null` (repli sur le score local).
 */
#[WhenNot(env: 'test')]
#[AsAlias(CompromisedPasswordChecker::class)]
final readonly class HibpCompromisedPasswordChecker implements CompromisedPasswordChecker
{
    public const string ENDPOINT = 'https://api.pwnedpasswords.com/range/';
    public const float TIMEOUT_SECONDS = 2.0;

    public function __construct(private HttpClientInterface $httpClient)
    {
    }

    public function isCompromised(#[\SensitiveParameter] string $password): ?bool
    {
        $hash = strtoupper(sha1($password));
        $prefix = substr($hash, 0, 5);
        $suffix = substr($hash, 5);

        try {
            $response = $this->httpClient->request('GET', self::ENDPOINT.$prefix, [
                'timeout' => self::TIMEOUT_SECONDS,
                'max_duration' => self::TIMEOUT_SECONDS,
                'headers' => ['Add-Padding' => 'true'],
            ]);
            if (200 !== $response->getStatusCode()) {
                return null;
            }
            $body = $response->getContent();
        } catch (ExceptionInterface) {
            return null;
        }

        foreach (preg_split('/\R/', $body) ?: [] as $line) {
            [$candidate, $count] = explode(':', trim($line)) + [1 => '0'];
            if (0 === strcasecmp($candidate, $suffix)) {
                return (int) $count > 0;
            }
        }

        return false;
    }
}
