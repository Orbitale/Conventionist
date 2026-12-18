<?php

declare(strict_types=1);

namespace App\Account\Profile;

use App\Account\Email\EmailCanonicalizer;
use App\Account\Event\AccountEmailVerified;
use App\Account\Mail\MailOutcome;
use App\Account\Mail\MailTemplate;
use App\Account\Mail\SiteLinks;
use App\Account\Mail\TransactionalMailer;
use App\Account\Token\AccountTokenManager;
use App\Account\Token\AccountTokenPurpose;
use App\Account\UserDirectory;
use App\Entity\User;
use App\Security\Audit\AuditLogger;
use App\Security\Doctrine\Transaction;
use App\Security\Http\ApiProblemException;
use App\Security\RateLimit\RateLimitGuard;
use App\Security\Session\SessionManager;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Changement d'e-mail (CPT-04, SEC-24) : effectif seulement après vérification de la nouvelle
 * adresse ; l'ancienne reçoit dès la demande un lien d'annulation valable 7 jours, qui annule les
 * demandes en cours, rétablit l'ancienne adresse si elle a changé et révoque les sessions.
 * La réponse est identique que la nouvelle adresse ait déjà un compte ou non.
 */
final readonly class EmailChange
{
    public function __construct(
        private UserDirectory $users,
        private EntityManagerInterface $em,
        private AccountTokenManager $tokens,
        private TransactionalMailer $mailer,
        private SiteLinks $links,
        private SessionManager $sessions,
        private RateLimitGuard $rateLimit,
        private AuditLogger $audit,
        private EventDispatcherInterface $events,
    ) {
    }

    public function request(User $user, string $newEmail): MailOutcome
    {
        $this->rateLimit->consume('email_change_account', $this->rateLimit->accountKey($user));

        $newEmail = EmailCanonicalizer::canonicalize($newEmail);
        $this->tokens->invalidate(AccountTokenPurpose::EmailChangeConfirm, $user);
        if ($newEmail === $user->getEmail() || true === $this->users->findByEmail($newEmail)?->isVerified()) {
            return new MailOutcome(MailOutcome::BLOCKED);
        }

        $cancel = $this->tokens->issue(AccountTokenPurpose::EmailChangeCancel, $user, ['oldEmail' => $user->getEmail(), 'newEmail' => $newEmail]);
        $this->mailer->toAccount($user, new MailTemplate('email_change_requested', link: $this->links->page($user->getLocale(), SiteLinks::EMAIL_CHANGE_CANCEL, $cancel)));

        $confirm = $this->tokens->issue(AccountTokenPurpose::EmailChangeConfirm, $user, ['newEmail' => $newEmail]);
        $this->audit->log('account.email_change_requested', $user);

        return $this->mailer->toUnverifiedAddress($newEmail, $user->getLocale(), new MailTemplate('email_change_confirm', link: $this->links->page($user->getLocale(), SiteLinks::EMAIL_CHANGE, $confirm)));
    }

    public function confirm(#[\SensitiveParameter] string $token): void
    {
        $accountToken = $this->tokens->peek(AccountTokenPurpose::EmailChangeConfirm, $token);
        $user = $accountToken->getUser() ?? throw self::invalidToken();
        $newEmail = $accountToken->getString('newEmail');

        try {
            Transaction::run($this->em, function () use ($user, $newEmail, $token): void {
                $this->em->refresh($user, LockMode::PESSIMISTIC_WRITE);
                $this->tokens->consume(AccountTokenPurpose::EmailChangeConfirm, $token);
                if (!$user->isActive() || '' === $newEmail) {
                    throw self::invalidToken();
                }
                $this->users->releaseUnverified($newEmail);
                if (null !== $this->users->findByEmail($newEmail)) {
                    throw self::invalidToken();
                }
                $this->moveTo($user, $newEmail);
            });
        } catch (UniqueConstraintViolationException) {
            throw self::invalidToken();
        }

        $this->audit->log('account.email_changed', $user, actor: $user);
        $this->events->dispatch(new AccountEmailVerified($user));
    }

    /**
     * Le lien ramène à l'adresse qui l'a reçu, quels que soient les changements survenus depuis. Il
     * annule les demandes en cours et les liens d'annulation plus récents : reçus à une adresse que
     * ce lien vient de défaire, ils permettraient d'y revenir. Les sessions sont révoquées.
     */
    public function cancel(#[\SensitiveParameter] string $token): void
    {
        $accountToken = $this->tokens->peek(AccountTokenPurpose::EmailChangeCancel, $token);
        $user = $accountToken->getUser() ?? throw self::invalidToken();
        $oldEmail = $accountToken->getString('oldEmail');

        try {
            Transaction::run($this->em, function () use ($user, $oldEmail, $token, $accountToken): void {
                $this->em->refresh($user, LockMode::PESSIMISTIC_WRITE);
                $this->tokens->consume(AccountTokenPurpose::EmailChangeCancel, $token);
                if ($user->isDeleted() || '' === $oldEmail) {
                    throw self::invalidToken();
                }
                if ($user->getEmail() !== $oldEmail) {
                    // Un compte jamais vérifié, créé entre-temps à l'ancienne adresse, ne bloque pas le retour.
                    $this->users->releaseUnverified($oldEmail);
                    if (null !== $this->users->findByEmail($oldEmail)) {
                        throw ApiProblemException::conflict('email_taken', 'L\'ancienne adresse n\'est plus disponible.');
                    }
                }
                $this->moveTo($user, $oldEmail);
                $this->tokens->invalidate(AccountTokenPurpose::EmailChangeConfirm, $user);
                $this->tokens->invalidateIssuedAfter($accountToken);
                $this->sessions->revokeAll($user);
            });
        } catch (UniqueConstraintViolationException) {
            throw ApiProblemException::conflict('email_taken', 'L\'ancienne adresse n\'est plus disponible.');
        }

        $this->audit->log('account.email_change_cancelled', $user, actor: $user);
    }

    /**
     * Un lien de réinitialisation envoyé à l'adresse quittée ne vaut plus.
     */
    private function moveTo(User $user, string $email): void
    {
        $user->setEmail($email);
        $this->em->flush();
        $this->tokens->invalidate(AccountTokenPurpose::ResetPassword, $user);
    }

    private static function invalidToken(): ApiProblemException
    {
        return ApiProblemException::badRequest('invalid_token', 'Lien invalide, expiré ou déjà utilisé.');
    }
}
