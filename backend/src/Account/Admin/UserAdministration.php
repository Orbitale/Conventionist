<?php

declare(strict_types=1);

namespace App\Account\Admin;

use App\Account\Email\EmailCanonicalizer;
use App\Account\Event\AccountEmailVerified;
use App\Account\Instance\InstanceSettingsStore;
use App\Account\Mail\MailOutcome;
use App\Account\Mail\MailTemplate;
use App\Account\Mail\SiteLinks;
use App\Account\Mail\TransactionalMailer;
use App\Account\Password\PasswordManager;
use App\Account\Registration\AccountRegistration;
use App\Account\Role\GlobalRoleManager;
use App\Account\Token\AccountTokenManager;
use App\Account\Token\AccountTokenPurpose;
use App\Account\UserDirectory;
use App\Entity\User;
use App\Security\Audit\AuditLogger;
use App\Security\Http\ApiProblemException;
use App\Security\RateLimit\RateLimitGuard;
use App\Security\Session\SessionManager;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;

/**
 * Administration des comptes par un super-administrateur (INST-04, INST-05).
 */
final readonly class UserAdministration
{
    public const string ROLE_NONE = 'none';
    public const string ROLE_ADMIN = 'admin';

    /**
     * @param iterable<AccountRelationsProvider> $relationsProviders
     */
    public function __construct(
        #[AutowireIterator('app.account_relations_provider')]
        private iterable $relationsProviders,
        private UserDirectory $users,
        private GlobalRoleManager $roles,
        private SessionManager $sessions,
        private AccountTokenManager $tokens,
        private AccountRegistration $registration,
        private PasswordManager $passwords,
        private TransactionalMailer $mailer,
        private SiteLinks $links,
        private InstanceSettingsStore $settings,
        private RateLimitGuard $rateLimit,
        private PasswordHasherFactoryInterface $hashers,
        private AuditLogger $audit,
        private EntityManagerInterface $em,
        private ClockInterface $clock,
        private EventDispatcherInterface $events,
    ) {
    }

    /**
     * Invitation de compte (INST-04) : lien à usage unique valable 48 h pour définir son mot de
     * passe. Si l'adresse a déjà un compte, rien ne se passe ; la réponse de l'appelant est la
     * même dans les deux cas. Aucun compte n'est créé avant l'acceptation (SEC-22) ; jamais SA.
     *
     * @param self::ROLE_* $initialRole
     */
    public function invite(User $actor, string $email, string $displayName, string $initialRole, ?string $locale): MailOutcome
    {
        $this->rateLimit->consume('invitation_account', $this->rateLimit->accountKey($actor));

        $email = EmailCanonicalizer::canonicalize($email);
        // Un compte jamais vérifié n'est à personne : il ne prive pas l'adresse de son invitation.
        if (true === $this->users->findByEmail($email)?->isVerified()) {
            return new MailOutcome(MailOutcome::BLOCKED);
        }

        $locale = $this->settings->normalizeLocale($locale);
        $token = $this->tokens->issue(AccountTokenPurpose::AccountInvitation, null, [
            'email' => $email,
            'displayName' => $displayName,
            'role' => self::ROLE_ADMIN === $initialRole ? self::ROLE_ADMIN : self::ROLE_NONE,
            'locale' => $locale,
            'invitedBy' => $actor->getId()->toRfc4122(),
        ]);
        $this->audit->log('account.invited', null, ['role' => $initialRole], actor: $actor);

        // Adresse non vérifiée : aucun texte saisi par un tiers (pas même le nom, SEC-29).
        return $this->mailer->toUnverifiedAddress($email, $locale, new MailTemplate('account_invitation', link: $this->links->page($locale, SiteLinks::ACCOUNT_INVITATION, $token)));
    }

    /**
     * Acceptation d'une invitation de compte : le lien reçu prouve l'adresse, le compte naît vérifié.
     */
    public function acceptInvitation(#[\SensitiveParameter] string $token, #[\SensitiveParameter] string $password): User
    {
        $accountToken = $this->tokens->consume(AccountTokenPurpose::AccountInvitation, $token);
        $email = $accountToken->getString('email');
        if ('' === $email || !$this->mayStillInvite($accountToken->getString('invitedBy'))) {
            throw ApiProblemException::badRequest('invalid_token', 'Lien invalide, expiré ou déjà utilisé.');
        }
        $this->users->releaseUnverified($email);
        if (null !== $this->users->findByEmail($email)) {
            throw ApiProblemException::badRequest('invalid_token', 'Lien invalide, expiré ou déjà utilisé.');
        }

        $now = $this->clock->now();
        $user = new User($email, $accountToken->getString('displayName'), $this->settings->normalizeLocale($accountToken->getString('locale')), $now);
        $user->setPassword($this->hashers->getPasswordHasher(User::class)->hash($password));
        $user->markVerified($now);
        if (self::ROLE_ADMIN === $accountToken->getString('role')) {
            $user->grantRole(User::ROLE_ADMIN);
        }
        $this->em->persist($user);
        try {
            $this->em->flush();
        } catch (UniqueConstraintViolationException) {
            throw ApiProblemException::badRequest('invalid_token', 'Lien invalide, expiré ou déjà utilisé.');
        }

        $this->audit->log('account.invitation_accepted', $user, ['role' => $accountToken->getString('role')], actor: $user);
        $this->events->dispatch(new AccountEmailVerified($user));

        return $user;
    }

    /**
     * L'invitation tombe avec les droits de qui l'a envoyée : il doit encore être super-administrateur.
     */
    private function mayStillInvite(string $inviterId): bool
    {
        $inviter = $this->users->find($inviterId);

        return null !== $inviter && $inviter->isActive() && $inviter->isSuperAdmin();
    }

    public function grantRole(User $actor, User $target, string $role): void
    {
        $this->roles->grant($actor, $target, $role);
    }

    public function revokeRole(User $actor, User $target, string $role): void
    {
        $this->roles->revoke($actor, $target, $role);
    }

    public function disable(User $actor, User $target): void
    {
        $address = $target->isActive() ? $target : null;
        // L'e-mail part avant la désactivation, à l'adresse stockée (NOTIF-09).
        $this->roles->disable($actor, $target, $this->clock->now());
        if (null !== $address) {
            $this->mailer->toAccount($target, new MailTemplate('account_disabled'));
        }
    }

    public function enable(User $actor, User $target): void
    {
        if (!$target->isDisabled() || $target->isDeleted()) {
            return;
        }
        $target->enable();
        $this->em->flush();
        $this->audit->log('account.enabled', $target, actor: $actor);
    }

    public function revokeSessions(User $actor, User $target): void
    {
        $this->sessions->revokeAll($target);
        $this->audit->log('account.sessions_revoked', $target, actor: $actor);
    }

    public function resendVerification(User $actor, User $target): void
    {
        if ($target->isVerified()) {
            throw ApiProblemException::conflict('already_verified', 'L\'adresse de ce compte est déjà vérifiée.');
        }
        $this->registration->sendVerification($target);
        $this->audit->log('account.verification_resent', $target, actor: $actor);
    }

    /**
     * Forcer une réinitialisation : le mot de passe actuel ne sert plus, les sessions sont
     * révoquées, le compte reçoit un lien de réinitialisation.
     */
    public function forcePasswordReset(User $actor, User $target): void
    {
        if (!$target->isActive()) {
            throw ApiProblemException::conflict('account_inactive', 'Le compte doit être vérifié et actif.');
        }
        $target->setPassword(null);
        $this->em->flush();
        $this->sessions->revokeAll($target);
        $this->passwords->sendResetLink($target);
        $this->audit->log('account.password_reset_forced', $target, actor: $actor);
    }

    /**
     * @return list<AccountRelation>
     */
    public function relationsOf(User $user): array
    {
        $relations = [];
        foreach ($this->relationsProviders as $provider) {
            foreach ($provider->relationsOf($user) as $relation) {
                $relations[] = $relation;
            }
        }

        return $relations;
    }
}
