<?php

declare(strict_types=1);

namespace App\Security\Session;

use App\Account\Session\Transport;
use App\Entity\AuthSession;
use App\Entity\User;

/**
 * Durées des sessions (SECURITY annexe A). Elles dépendent du rôle **courant** du compte : un
 * compte devenu super-administrateur voit ses sessions raccourcies immédiatement.
 */
final class SessionPolicy
{
    public const int MAX_ACTIVE_SESSIONS = 20;
    /** Fenêtre de ré-authentification (SEC-24). */
    public const int RECENT_AUTH_SECONDS = 600;
    /** `lastActiveAt` n'est réécrit qu'au-delà de cet écart, pour ne pas écrire à chaque requête. */
    public const int TOUCH_INTERVAL_SECONDS = 60;

    private const int HOUR = 3600;
    private const int DAY = 86400;

    public static function idleSeconds(User $user, Transport $transport): int
    {
        if ($user->isSuperAdmin()) {
            return 12 * self::HOUR;
        }

        return (Transport::App === $transport ? 60 : 30) * self::DAY;
    }

    public static function absoluteSeconds(User $user, Transport $transport): int
    {
        if ($user->isSuperAdmin()) {
            return 7 * self::DAY;
        }

        return (Transport::App === $transport ? 180 : 90) * self::DAY;
    }

    public static function expiresAt(AuthSession $session): \DateTimeImmutable
    {
        $user = $session->getUser();
        $absolute = $session->getCreatedAt()->getTimestamp() + self::absoluteSeconds($user, $session->getTransport());
        $idle = $session->getLastActiveAt()->getTimestamp() + self::idleSeconds($user, $session->getTransport());

        return new \DateTimeImmutable('@'.min($absolute, $idle));
    }

    public static function isValid(AuthSession $session, \DateTimeImmutable $now): bool
    {
        return !$session->isRevoked() && $session->getUser()->isActive() && $now < self::expiresAt($session);
    }

    public static function isRecentlyAuthenticated(AuthSession $session, \DateTimeImmutable $now): bool
    {
        $at = $session->getReauthenticatedAt();

        return null !== $at && $now->getTimestamp() - $at->getTimestamp() < self::RECENT_AUTH_SECONDS && $at <= $now;
    }
}
