<?php

declare(strict_types=1);

namespace App\Account\Password;

use App\Account\Email\EmailCanonicalizer;
use App\Account\Mail\MailTemplate;
use App\Account\Mail\SiteLinks;
use App\Account\Mail\TransactionalMailer;
use App\Account\Token\AccountTokenManager;
use App\Account\Token\AccountTokenPurpose;
use App\Account\UserDirectory;
use App\Entity\AuthSession;
use App\Entity\User;
use App\Security\Audit\AuditLogger;
use App\Security\Demo\DemoMode;
use App\Security\Http\ApiProblemException;
use App\Security\RateLimit\RateLimitGuard;
use App\Security\Session\SessionManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;

/**
 * Mot de passe oublié, réinitialisation (CPT-03) et changement (CPT-04).
 */
final readonly class PasswordManager
{
    public function __construct(
        private UserDirectory $users,
        private EntityManagerInterface $em,
        private PasswordHasherFactoryInterface $hashers,
        private AccountTokenManager $tokens,
        private TransactionalMailer $mailer,
        private SiteLinks $links,
        private SessionManager $sessions,
        private RateLimitGuard $rateLimit,
        private DemoMode $demo,
        private AuditLogger $audit,
    ) {
    }

    /**
     * Réponse identique que le compte existe ou non. Désactivé en démonstration (SEC-19).
     */
    public function requestReset(string $email): void
    {
        $this->demo->denyIfEnabled();
        $this->rateLimit->consume('public_form_ip', $this->rateLimit->clientKey());

        $canonical = EmailCanonicalizer::tryCanonicalize($email);
        $user = null === $canonical ? null : $this->users->findByEmail($canonical);
        if (null !== $user && $user->isActive()) {
            $this->sendResetLink($user);
        }
    }

    public function sendResetLink(User $user): void
    {
        $token = $this->tokens->issue(AccountTokenPurpose::ResetPassword, $user);
        $this->mailer->toAccount($user, new MailTemplate('reset_password', link: $this->links->page($user->getLocale(), SiteLinks::RESET_PASSWORD, $token)));
    }

    /**
     * La réinitialisation révoque toutes les sessions (SEC-11).
     */
    public function reset(#[\SensitiveParameter] string $token, #[\SensitiveParameter] string $newPassword): void
    {
        $this->demo->denyIfEnabled();

        $user = $this->tokens->consume(AccountTokenPurpose::ResetPassword, $token)->getUser();
        if (null === $user || !$user->isActive()) {
            throw ApiProblemException::badRequest('invalid_token', 'Lien invalide, expiré ou déjà utilisé.');
        }

        $this->apply($user, $newPassword, null);
        $this->audit->log('account.password_reset', $user, actor: $user);
    }

    /**
     * Changement par le titulaire (ré-authentifié) : toutes les **autres** sessions sont révoquées.
     */
    public function change(User $user, #[\SensitiveParameter] string $newPassword, AuthSession $current): void
    {
        $this->apply($user, $newPassword, $current);
        $this->audit->log('account.password_changed', $user);
    }

    private function apply(User $user, #[\SensitiveParameter] string $newPassword, ?AuthSession $keep): void
    {
        $user->setPassword($this->hashers->getPasswordHasher(User::class)->hash($newPassword));
        $this->em->flush();
        $this->tokens->invalidate(AccountTokenPurpose::ResetPassword, $user);
        // Une demande de changement d'adresse faite avec l'ancien mot de passe ne doit plus aboutir.
        $this->tokens->invalidate(AccountTokenPurpose::EmailChangeConfirm, $user);
        $this->sessions->revokeAll($user, $keep);
        $this->mailer->toAccount($user, new MailTemplate('password_changed'));
    }
}
