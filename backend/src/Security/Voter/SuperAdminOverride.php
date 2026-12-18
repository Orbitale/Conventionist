<?php

declare(strict_types=1);

namespace App\Security\Voter;

use App\Account\Totp\TotpManager;
use App\Entity\User;
use App\Security\Audit\AuditLogger;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

/**
 * ROL-06 : un super-administrateur (second facteur actif) agit comme gestionnaire de tout, mais
 * ses **écritures** sur un objet qu'il ne gère pas sont tracées (SEC-12, action
 * `super_admin.override`). Les voters de domaine passent par `ObjectVoter`, qui s'en charge.
 */
final readonly class SuperAdminOverride
{
    private const string ATTRIBUTE = '_conventionist_sa_overrides';

    public function __construct(private TotpManager $totp, private RequestStack $requests, private AuditLogger $audit)
    {
    }

    public function applies(?User $user): bool
    {
        return null !== $user && $user->isActive() && $user->isSuperAdmin() && $this->totp->isEnabled($user);
    }

    public function record(string $attribute, object $subject): void
    {
        $request = $this->requests->getMainRequest();
        if (null === $request) {
            return;
        }

        /** @var list<array{string, object}> $overrides */
        $overrides = $request->attributes->get(self::ATTRIBUTE, []);
        $overrides[] = [$attribute, $subject];
        $request->attributes->set(self::ATTRIBUTE, $overrides);
    }

    #[AsEventListener]
    public function onResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || $request->isMethodSafe() || !$event->getResponse()->isSuccessful()) {
            return;
        }

        /** @var list<array{string, object}> $overrides */
        $overrides = $request->attributes->get(self::ATTRIBUTE, []);
        $request->attributes->remove(self::ATTRIBUTE);
        $seen = [];
        foreach ($overrides as [$attribute, $subject]) {
            $key = $attribute.'#'.spl_object_id($subject);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $this->audit->log('super_admin.override', $subject, ['attribute' => $attribute, 'method' => $request->getMethod(), 'route' => $request->attributes->get('_route')]);
        }
    }
}
