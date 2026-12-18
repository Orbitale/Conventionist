<?php

declare(strict_types=1);

namespace App\Security\Http;

use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Motif d'un refus d'accès, posé par un voter et repris dans le corps du 403 (`code`), pour que le
 * client sache quoi proposer : `reauthentication_required` (SEC-24), `totp_setup_required`
 * (SEC-26), `demo_locked` (DEMO-03). Sans motif : `access_denied`.
 */
final readonly class DenialReason
{
    public const string ATTRIBUTE = '_conventionist_denial_reason';
    public const string REAUTHENTICATION_REQUIRED = 'reauthentication_required';
    public const string TOTP_SETUP_REQUIRED = 'totp_setup_required';
    public const string DEMO_LOCKED = 'demo_locked';

    public function __construct(private RequestStack $requests)
    {
    }

    public function set(string $code): void
    {
        $this->requests->getMainRequest()?->attributes->set(self::ATTRIBUTE, $code);
    }

    public function get(): ?string
    {
        $code = $this->requests->getMainRequest()?->attributes->get(self::ATTRIBUTE);

        return \is_string($code) ? $code : null;
    }
}
