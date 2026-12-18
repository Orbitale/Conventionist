<?php

declare(strict_types=1);

namespace App\Account\Export;

use App\Account\Invitation\InvitationManager;
use App\Account\Totp\TotpManager;
use App\Entity\AuthSession;
use App\Entity\Invitation;
use App\Entity\User;
use App\Security\Audit\AuditLogger;
use App\Security\RateLimit\RateLimitGuard;
use App\Security\Session\SessionManager;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Fichier « Mes données » (CPT-06) : 10 téléchargements par heure et par compte, journalisés.
 */
final readonly class AccountDataExport
{
    /**
     * @param iterable<AccountDataExporter> $exporters
     */
    public function __construct(
        #[AutowireIterator('app.account_data_exporter')]
        private iterable $exporters,
        private SessionManager $sessions,
        private InvitationManager $invitations,
        private TotpManager $totp,
        private RateLimitGuard $rateLimit,
        private AuditLogger $audit,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function export(User $user): array
    {
        $this->rateLimit->consume('data_download_account', $this->rateLimit->accountKey($user));

        $data = [
            'generatedAt' => $this->clock->now()->format(\DATE_ATOM),
            'account' => [
                'id' => $user->getId()->toRfc4122(),
                'email' => $user->getEmail(),
                'displayName' => $user->getDisplayName(),
                'locale' => $user->getLocale(),
                'roles' => $user->getStoredRoles(),
                'createdAt' => $user->getCreatedAt()->format(\DATE_ATOM),
                'verifiedAt' => $user->getVerifiedAt()?->format(\DATE_ATOM),
                'lastLoginAt' => $user->getLastLoginAt()?->format(\DATE_ATOM),
                'totpEnabled' => $this->totp->isEnabled($user),
            ],
            'sessions' => array_map(static fn (AuthSession $s): array => [
                'transport' => $s->getTransport()->value,
                'device' => $s->getDevice(),
                'createdAt' => $s->getCreatedAt()->format(\DATE_ATOM),
                'lastActiveAt' => $s->getLastActiveAt()->format(\DATE_ATOM),
            ], $this->sessions->activeSessions($user)),
            'invitations' => array_map(static fn (Invitation $i): array => [
                'type' => $i->getType(),
                'object' => $i->getTargetLabel(),
                'createdAt' => $i->getCreatedAt()->format(\DATE_ATOM),
                'expiresAt' => $i->getExpiresAt()->format(\DATE_ATOM),
            ], $this->invitations->pendingForUser($user)),
        ];

        foreach ($this->exporters as $exporter) {
            $data[$exporter->section()] = $exporter->export($user);
        }

        $this->audit->log('account.data_exported', $user);

        return $data;
    }
}
