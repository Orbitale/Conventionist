<?php

declare(strict_types=1);

namespace App\Account\Maintenance;

use App\Account\Login\LoginThrottler;
use App\Account\Token\AccountTokenManager;
use App\Account\Token\AccountTokenPurpose;
use App\Entity\AccountToken;
use App\Entity\AuthSession;
use App\Entity\Invitation;
use App\Entity\User;
use App\Security\Audit\AuditLogger;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

/**
 * Tâches périodiques des comptes (ARCHITECTURE §3.1) : suppression des comptes non vérifiés après
 * 7 jours (CPT-01), purge du journal d'audit à 12 mois (SEC-12), des jetons, sessions et
 * invitations échus. Lancée chaque jour par le planificateur, ou par `bin/console
 * app:account:maintenance` en mode sans processus de fond.
 */
#[AsPeriodicTask(frequency: '1 day', jitter: 600)]
final readonly class AccountMaintenance
{
    public function __construct(
        private EntityManagerInterface $em,
        private ClockInterface $clock,
        private AuditLogger $audit,
        private AccountTokenManager $tokens,
        private LoginThrottler $throttler,
    ) {
    }

    /**
     * @return array{unverifiedAccounts: int, auditEntries: int, tokens: int, sessions: int, invitations: int}
     */
    public function __invoke(): array
    {
        $now = $this->clock->now();

        $unverified = $this->em->createQuery('DELETE FROM '.User::class.' u WHERE u.verifiedAt IS NULL AND u.deletedAt IS NULL AND u.createdAt < :limit AND NOT EXISTS (SELECT 1 FROM '.AccountToken::class.' t WHERE t.user = u AND t.purpose = :verify AND t.expiresAt > :now)')
            // Une inscription toute récente à cette adresse garde son lien valable 24 h.
            ->setParameter('limit', $now->modify('-7 days'))->setParameter('verify', AccountTokenPurpose::VerifyEmail)->setParameter('now', $now)->execute();
        $sessions = $this->em->createQuery('DELETE FROM '.AuthSession::class.' s WHERE s.createdAt < :absolute OR s.revokedAt < :revoked')
            ->setParameter('absolute', $now->modify('-180 days'))->setParameter('revoked', $now->modify('-30 days'))->execute();
        $invitations = $this->em->createQuery('DELETE FROM '.Invitation::class.' i WHERE i.expiresAt < :limit')
            ->setParameter('limit', $now->modify('-30 days'))->execute();
        $this->throttler->purgeOlderThan($now->modify('-1 day'));

        return [
            'unverifiedAccounts' => $unverified,
            'auditEntries' => $this->audit->purgeOlderThan($now->modify('-12 months')),
            'tokens' => $this->tokens->purgeExpired(),
            'sessions' => $sessions,
            'invitations' => $invitations,
        ];
    }
}
