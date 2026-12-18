<?php

declare(strict_types=1);

namespace App\Account\Deletion;

use App\Account\Instance\InstanceSettingsStore;
use App\Account\Invitation\InvitationManager;
use App\Account\Mail\MailTemplate;
use App\Account\Mail\TransactionalMailer;
use App\Account\Token\AccountTokenManager;
use App\Account\Totp\TotpManager;
use App\Account\UserDirectory;
use App\Entity\User;
use App\Security\Audit\AuditLogger;
use App\Security\Http\ApiProblemException;
use App\Security\Session\SessionManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Suppression de son compte (CPT-06), immédiate, sous le verrou d'instance (SEC-14).
 */
final readonly class AccountDeletion
{
    /**
     * @param iterable<AccountDeletionBlockerProvider> $blockerProviders
     * @param iterable<AccountDeletionHandler>         $handlers
     */
    public function __construct(
        #[AutowireIterator('app.account_deletion_blocker')]
        private iterable $blockerProviders,
        #[AutowireIterator('app.account_deletion_handler')]
        private iterable $handlers,
        private InstanceSettingsStore $settings,
        private UserDirectory $users,
        private SessionManager $sessions,
        private AccountTokenManager $tokens,
        private TotpManager $totp,
        private InvitationManager $invitations,
        private TransactionalMailer $mailer,
        private AuditLogger $audit,
        private EntityManagerInterface $em,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return list<DeletionBlocker>
     */
    public function blockers(User $user): array
    {
        $blockers = [];
        if ($user->isSuperAdmin() && [] === array_filter($this->users->activeSuperAdmins(), static fn (User $admin): bool => $admin !== $user)) {
            $blockers[] = new DeletionBlocker('last_super_admin', 'instance', null, 'Dernier super-administrateur actif');
        }
        foreach ($this->blockerProviders as $provider) {
            foreach ($provider->blockersFor($user) as $blocker) {
                $blockers[] = $blocker;
            }
        }

        return $blockers;
    }

    /**
     * @throws ApiProblemException 409 `has_dependents` avec la liste de ce qui bloque
     */
    public function delete(User $user): void
    {
        $this->settings->synchronized(function () use ($user): void {
            $blockers = $this->blockers($user);
            if ([] !== $blockers) {
                throw ApiProblemException::conflict('has_dependents', 'Le compte ne peut pas être supprimé.', ['blockers' => array_map(static fn (DeletionBlocker $b): array => $b->toArray(), $blockers)]);
            }

            // Dernier e-mail, à l'adresse encore stockée (NOTIF-09).
            $this->mailer->toAccount($user, new MailTemplate('account_deleted'));

            foreach ($this->handlers as $handler) {
                $handler->onAccountDeletion($user);
            }

            $this->audit->log('account.deleted', $user);
            $this->invitations->revokeAllForAddress($user->getEmail());
            $this->invitations->revokeAllSentBy($user);
            $this->sessions->revokeAll($user);
            $this->tokens->invalidateAll($user);
            $this->totp->disable($user);
            $user->anonymize($this->clock->now());
            $this->em->flush();
            $this->audit->forgetActor($user);
        });
    }
}
