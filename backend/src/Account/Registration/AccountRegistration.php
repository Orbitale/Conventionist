<?php

declare(strict_types=1);

namespace App\Account\Registration;

use App\Account\Email\EmailCanonicalizer;
use App\Account\Event\AccountEmailVerified;
use App\Account\Instance\InstanceSettingsStore;
use App\Account\Invitation\InvitationManager;
use App\Account\Login\CredentialsChecker;
use App\Account\Mail\MailOutcome;
use App\Account\Mail\MailTemplate;
use App\Account\Mail\SiteLinks;
use App\Account\Mail\TransactionalMailer;
use App\Account\Token\AccountTokenManager;
use App\Account\Token\AccountTokenPurpose;
use App\Account\UserDirectory;
use App\Entity\User;
use App\Security\Audit\AuditLogger;
use App\Security\Demo\DemoMode;
use App\Security\Doctrine\Transaction;
use App\Security\Http\ApiProblemException;
use App\Security\RateLimit\RateLimitGuard;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;

/**
 * Création de compte et vérification d'e-mail (CPT-01). La réponse est identique que l'adresse ait
 * déjà un compte ou non ; le travail effectué aussi (le mot de passe est haché dans tous les cas).
 *
 * Tant que l'adresse n'est pas prouvée, n'importe qui a pu la saisir. Le mot de passe et le nom ne
 * sont donc **pas** posés sur le compte : ils restent une *tentative*, portée par le jeton de
 * vérification envoyé. La vérification demande le lien (preuve de l'adresse) **et** le mot de passe
 * de la tentative (preuve qu'elle vient de la même personne) ; toutes les autres sont effacées.
 *
 * @phpstan-type Attempt array{password: string, displayName: string, locale: string}
 */
final readonly class AccountRegistration
{
    /** Tentatives reprises par un renvoi du lien : au-delà, seules les plus récentes. */
    public const int RESENT_ATTEMPTS = 10;

    public function __construct(
        private UserDirectory $users,
        private EntityManagerInterface $em,
        private ClockInterface $clock,
        private PasswordHasherFactoryInterface $hashers,
        private AccountTokenManager $tokens,
        private TransactionalMailer $mailer,
        private SiteLinks $links,
        private InstanceSettingsStore $settings,
        private InvitationManager $invitations,
        private RateLimitGuard $rateLimit,
        private DemoMode $demo,
        private AuditLogger $audit,
        private EventDispatcherInterface $events,
        private CredentialsChecker $credentials,
    ) {
    }

    /**
     * @param string|null $invitationToken jeton d'une invitation à un rôle contextuel (ROL-04) : il
     *                                     permet de créer le compte de l'adresse invitée même si
     *                                     la création publique est fermée
     */
    public function register(string $displayName, string $email, #[\SensitiveParameter] string $password, ?string $locale, #[\SensitiveParameter] ?string $invitationToken = null): void
    {
        $this->demo->denyIfEnabled();
        $this->rateLimit->consume('public_form_ip', $this->rateLimit->clientKey());

        $email = EmailCanonicalizer::canonicalize($email);
        if (!$this->settings->current()->isRegistrationOpen()
            && (null === $invitationToken || !$this->invitations->tokenMatchesAddress($invitationToken, $email))) {
            throw ApiProblemException::forbidden('registration_closed', 'La création de comptes est fermée sur cette instance.');
        }

        // Toujours haché, compte existant ou non : même temps de réponse.
        $hash = $this->hashers->getPasswordHasher(User::class)->hash($password);

        $user = $this->users->findByEmail($email);
        if (true === $user?->isVerified()) {
            return;
        }
        $locale = $this->settings->normalizeLocale($locale);
        if (null === $user) {
            // Ni mot de passe ni nom saisi : le compte n'est encore à personne.
            $user = new User($email, mb_substr($email, 0, 120), $locale, $this->clock->now());
            $this->em->persist($user);
            try {
                $this->em->flush();
            } catch (UniqueConstraintViolationException) {
                // Deux créations simultanées de la même adresse : la seconde répond comme la première.
                return;
            }
            $this->audit->log('account.created', $user, actor: $user);
        }

        $this->sendLink($user, [['password' => $hash, 'displayName' => $displayName, 'locale' => $locale]], $locale);
    }

    /**
     * Renvoi du lien de vérification : réponse identique dans tous les cas.
     */
    public function resendVerification(string $email): void
    {
        $this->rateLimit->consume('public_form_ip', $this->rateLimit->clientKey());

        $canonical = EmailCanonicalizer::tryCanonicalize($email);
        $user = null === $canonical ? null : $this->users->findByEmail($canonical);
        if (null !== $user && !$user->isVerified() && !$user->isDeleted()) {
            $this->sendVerification($user);
        }
    }

    /**
     * Nouveau lien pour un compte à vérifier. Il vaut pour les dernières tentatives : celui qui le
     * demande n'a donné qu'une adresse, c'est le mot de passe saisi à la vérification qui désigne la
     * sienne.
     */
    public function sendVerification(User $user): MailOutcome
    {
        $attempts = [];
        foreach ($this->tokens->payloads(AccountTokenPurpose::VerifyEmail, $user) as $payload) {
            foreach (self::attemptsIn($payload) as $attempt) {
                $attempts[$attempt['password']] ??= $attempt;
            }
        }
        $attempts = \array_slice(array_values($attempts), 0, self::RESENT_ATTEMPTS) ?: self::ownAttempt($user);
        if ([] === $attempts) {
            return new MailOutcome(MailOutcome::BLOCKED);
        }

        return $this->sendLink($user, $attempts, $attempts[0]['locale']);
    }

    /**
     * @throws ApiProblemException 400 `invalid_token` ; 401 `invalid_credentials` si le mot de passe n'est celui
     *                             d'aucune tentative du lien (le lien reste valable) ; 429
     */
    public function verify(#[\SensitiveParameter] string $token, #[\SensitiveParameter] string $password): User
    {
        $accountToken = $this->tokens->peek(AccountTokenPurpose::VerifyEmail, $token);
        $user = $accountToken->getUser() ?? throw self::invalidToken();
        $attempts = self::attemptsIn($accountToken->getPayload()) ?: self::ownAttempt($user);
        $attempt = $attempts[$this->credentials->checkAmong('verify:'.$user->getEmail(), $user, $password, array_column($attempts, 'password'), 'account.verification_failed')];

        Transaction::run($this->em, function () use ($user, $token, $attempt): void {
            // Deux liens suivis en même temps : une seule tentative l'emporte.
            $this->em->refresh($user, LockMode::PESSIMISTIC_WRITE);
            if ($user->isVerified()) {
                throw self::invalidToken();
            }
            $this->tokens->consume(AccountTokenPurpose::VerifyEmail, $token);
            $user->setPassword($attempt['password']);
            $user->setDisplayName($attempt['displayName']);
            $user->setLocale($attempt['locale']);
            $user->markVerified($this->clock->now());
            $this->em->flush();
            $this->tokens->forget(AccountTokenPurpose::VerifyEmail, $user);
        });
        $this->audit->log('account.verified', $user, actor: $user);
        $this->events->dispatch(new AccountEmailVerified($user));

        return $user;
    }

    /**
     * @param non-empty-list<Attempt> $attempts
     */
    private function sendLink(User $user, array $attempts, string $locale): MailOutcome
    {
        $token = $this->tokens->issue(AccountTokenPurpose::VerifyEmail, $user, ['attempts' => $attempts]);

        return $this->mailer->toUnverifiedAddress($user->getEmail(), $locale, new MailTemplate('verify_email', link: $this->links->page($locale, SiteLinks::VERIFY_EMAIL, $token)));
    }

    /**
     * Compte non vérifié créé avec son mot de passe hors du parcours public (données d'exemple).
     *
     * @return list<Attempt>
     */
    private static function ownAttempt(User $user): array
    {
        $hash = $user->getPassword();

        return null === $hash ? [] : [['password' => $hash, 'displayName' => $user->getDisplayName(), 'locale' => $user->getLocale()]];
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return list<Attempt>
     */
    private static function attemptsIn(array $payload): array
    {
        $attempts = [];
        foreach (\is_array($payload['attempts'] ?? null) ? $payload['attempts'] : [] as $attempt) {
            if (\is_array($attempt) && \is_string($attempt['password'] ?? null) && \is_string($attempt['displayName'] ?? null) && \is_string($attempt['locale'] ?? null)) {
                $attempts[] = ['password' => $attempt['password'], 'displayName' => $attempt['displayName'], 'locale' => $attempt['locale']];
            }
        }

        return $attempts;
    }

    private static function invalidToken(): ApiProblemException
    {
        return ApiProblemException::badRequest('invalid_token', 'Lien invalide, expiré ou déjà utilisé.');
    }
}
