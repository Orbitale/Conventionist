<?php

declare(strict_types=1);

namespace App\Security\Http;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Liste exacte des origines autorisées pour les requêtes par cookie (SEC-13) : l'origine du site
 * (`APP_PUBLIC_URL`) et, en déploiement séparé, `CORS_ALLOW_ORIGIN`. Jamais de motif ni de reflet.
 */
final readonly class AllowedOrigins
{
    /** @var list<string> */
    private array $origins;

    public function __construct(
        #[Autowire(env: 'APP_PUBLIC_URL')]
        string $publicUrl,
        #[Autowire(env: 'CORS_ALLOW_ORIGIN')]
        string $corsAllowOrigin,
    ) {
        $origins = [];
        foreach ([$publicUrl, $corsAllowOrigin] as $url) {
            $origin = self::originOf($url);
            if (null !== $origin) {
                $origins[] = $origin;
            }
        }
        $this->origins = array_values(array_unique($origins));
    }

    /**
     * @return list<string>
     */
    public function all(): array
    {
        return $this->origins;
    }

    public function contains(?string $origin): bool
    {
        return null !== $origin && 'null' !== $origin && \in_array($origin, $this->origins, true);
    }

    public static function originOf(string $url): ?string
    {
        $parts = parse_url(trim($url));
        if (false === $parts || !isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        return strtolower($parts['scheme']).'://'.strtolower($parts['host']).(isset($parts['port']) ? ':'.$parts['port'] : '');
    }
}
