<?php

declare(strict_types=1);

namespace App\Account\Login;

use App\Account\Email\EmailCanonicalizer;
use App\Account\Session\Transport;
use App\Account\UserDirectory;
use App\Entity\AuthSession;
use App\Security\Audit\AuditLogger;
use App\Security\Http\ApiProblemException;
use App\Security\Session\CurrentSession;
use App\Security\Session\SessionManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Connexion (CPT-02), déconnexion et ré-authentification (SEC-24).
 */
final readonly class LoginService
{
    public function __construct(
        private UserDirectory $users,
        private CredentialsChecker $credentials,
        private SessionManager $sessions,
        private CurrentSession $current,
        private AuditLogger $audit,
        private EntityManagerInterface $em,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Les états « non vérifié » et « désactivé » ne sont révélés qu'après un mot de passe correct.
     *
     * @return array{AuthSession, string} la session et son jeton en clair
     */
    public function login(string $email, #[\SensitiveParameter] string $password, #[\SensitiveParameter] ?string $totpCode, Transport $transport, string $device): array
    {
        $identifier = EmailCanonicalizer::tryCanonicalize($email) ?? 'invalid:'.hash('sha256', $email);
        $user = $this->users->findByEmail($identifier);
        if (true === $user?->isDeleted()) {
            $user = null;
        }

        $this->credentials->check($identifier, $user, $password, $totpCode, 'auth.login_failed');
        \assert(null !== $user);

        if (!$user->isVerified()) {
            throw ApiProblemException::forbidden('email_not_verified', 'Adresse e-mail non vérifiée.');
        }
        if ($user->isDisabled()) {
            throw ApiProblemException::forbidden('account_disabled', 'Compte désactivé.');
        }

        $user->setLastLoginAt($this->clock->now());
        [$session, $token] = $this->sessions->open($user, $transport, $device);
        $this->audit->log('auth.login', $user, ['transport' => $transport->value, 'session' => $session->getId()->toRfc4122()], actor: $user);

        return [$session, $token];
    }

    public function logout(): void
    {
        $session = $this->current->session();
        if (null !== $session) {
            $this->sessions->revoke($session);
            $this->audit->log('auth.logout', $session->getUser());
        }
    }

    /**
     * Ressaisie du mot de passe (et du TOTP s'il est actif) : valable 10 minutes sur cette session.
     */
    public function reauthenticate(#[\SensitiveParameter] string $password, #[\SensitiveParameter] ?string $totpCode): void
    {
        $session = $this->current->requireSession();
        $user = $session->getUser();

        $this->credentials->check($user->getEmail(), $user, $password, $totpCode, 'auth.reauthentication_failed');

        $session->markReauthenticated($this->clock->now());
        $this->em->flush();
    }
}
