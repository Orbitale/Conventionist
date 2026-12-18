<?php

declare(strict_types=1);

namespace App\Security\Session;

use Symfony\Component\HttpFoundation\Cookie;

/**
 * Cookie de session du site (SEC-11) : `__Host-conventionist`, `HttpOnly`, `Secure`,
 * `SameSite=Lax`, `Path=/`, sans `Domain`.
 */
final class SessionCookie
{
    public const string NAME = '__Host-conventionist';

    public static function create(#[\SensitiveParameter] string $token, \DateTimeImmutable $expiresAt): Cookie
    {
        return Cookie::create(self::NAME, $token, $expiresAt, '/', null, true, true, false, Cookie::SAMESITE_LAX);
    }

    public static function clear(): Cookie
    {
        return Cookie::create(self::NAME, '', 1, '/', null, true, true, false, Cookie::SAMESITE_LAX);
    }
}
