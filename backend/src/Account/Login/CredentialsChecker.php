<?php

declare(strict_types=1);

namespace App\Account\Login;

use App\Account\Totp\TotpManager;
use App\Entity\User;
use App\Security\Audit\AuditLogger;
use App\Security\Http\ApiProblemException;
use App\Security\RateLimit\RateLimitGuard;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * Vérification du mot de passe et du second facteur, commune à la connexion (CPT-02) et à la
 * ré-authentification (SEC-24), avec les limites de SEC-09 :
 *
 *  - par adresse cliente : 30 échecs par heure ;
 *  - par couple (compte, adresse) : 5 échecs par 15 minutes ;
 *  - par compte : délai progressif plafonné à 30 s, jamais de blocage.
 *
 * Seuls les **échecs** consomment les limites : plusieurs personnes derrière une même adresse (un
 * évènement, une salle) se connectent sans se gêner. Un seul message d'échec
 * (`invalid_credentials`) ; temps constant, que le compte existe ou non (hachage factice).
 */
final readonly class CredentialsChecker
{
    public function __construct(
        private PasswordHasherFactoryInterface $hashers,
        private TotpManager $totp,
        private RateLimitGuard $rateLimit,
        private LoginThrottler $throttler,
        private AuditLogger $audit,
        private EntityManagerInterface $em,
        private CacheInterface $cache,
    ) {
    }

    /**
     * @param string    $identifier adresse saisie, sous forme canonique si possible
     * @param User|null $user       compte correspondant, s'il existe
     *
     * @throws ApiProblemException 401 `invalid_credentials`, `totp_required` ou `invalid_totp` ; 429
     */
    public function check(string $identifier, ?User $user, #[\SensitiveParameter] string $password, #[\SensitiveParameter] ?string $totpCode, string $failureAction): void
    {
        [$clientKey, $pairKey] = $this->admit($identifier);

        $hasher = $this->hashers->getPasswordHasher(User::class);
        $hash = $user?->getPassword();
        $passwordValid = $hasher->verify($hash ?? $this->dummyHash(), $password) && null !== $hash;

        if (null === $user || !$passwordValid) {
            $this->fail($identifier, $user, $clientKey, $pairKey, $failureAction, 'invalid_credentials');
        }

        if ($this->totp->isEnabled($user)) {
            if (null === $totpCode || '' === trim($totpCode)) {
                // Mot de passe correct : le second facteur peut être demandé sans compter d'échec.
                throw ApiProblemException::unauthorized('totp_required', 'Code du second facteur requis.');
            }
            if (!$this->totp->verify($user, $totpCode)) {
                $this->fail($identifier, $user, $clientKey, $pairKey, $failureAction, 'invalid_totp');
            }
        }

        $this->succeed($identifier, $pairKey);

        if ($hasher->needsRehash((string) $hash)) {
            $user->setPassword($hasher->hash($password));
            $this->em->flush();
        }
    }

    /**
     * Mot de passe d'une des tentatives d'inscription d'un compte non vérifié, sous les mêmes limites.
     *
     * @param list<string> $hashes
     *
     * @return int rang de l'empreinte reconnue
     *
     * @throws ApiProblemException 401 `invalid_credentials` ; 429
     */
    public function checkAmong(string $identifier, User $user, #[\SensitiveParameter] string $password, #[\SensitiveParameter] array $hashes, string $failureAction): int
    {
        [$clientKey, $pairKey] = $this->admit($identifier);

        $hasher = $this->hashers->getPasswordHasher(User::class);
        foreach ($hashes as $index => $hash) {
            if ($hasher->verify($hash, $password)) {
                $this->succeed($identifier, $pairKey);

                return $index;
            }
        }

        $this->fail($identifier, $user, $clientKey, $pairKey, $failureAction, 'invalid_credentials');
    }

    /**
     * Les limites permettent-elles un essai ?
     *
     * @return array{string, string} clés de l'adresse cliente et du couple (compte, adresse)
     */
    private function admit(string $identifier): array
    {
        $clientKey = $this->rateLimit->clientKey();
        $pairKey = hash('sha256', $identifier.'|'.$clientKey);

        $this->rateLimit->ensureAvailable('login_ip', $clientKey);
        $this->rateLimit->ensureAvailable('login_account_ip', $pairKey);
        $delay = $this->throttler->remainingDelay($identifier);
        if ($delay > 0) {
            throw ApiProblemException::tooManyRequests($delay);
        }

        return [$clientKey, $pairKey];
    }

    private function succeed(string $identifier, string $pairKey): void
    {
        $this->rateLimit->reset('login_account_ip', $pairKey);
        $this->throttler->reset($identifier);
    }

    private function fail(string $identifier, ?User $user, string $clientKey, string $pairKey, string $action, string $code): never
    {
        $this->rateLimit->tryConsume('login_ip', $clientKey);
        $this->rateLimit->tryConsume('login_account_ip', $pairKey);
        $this->throttler->recordFailure($identifier);
        // Jamais l'identifiant saisi : une empreinte tronquée seulement (SEC-12).
        $this->audit->logFailure($action, null === $user ? ['identifier' => $this->audit->truncatedFingerprint($identifier)] : []);

        throw ApiProblemException::unauthorized($code, 'invalid_totp' === $code ? 'Code du second facteur incorrect.' : 'Adresse e-mail ou mot de passe incorrect.');
    }

    /**
     * Empreinte factice vérifiée quand le compte n'existe pas : même coût qu'une vraie vérification.
     */
    private function dummyHash(): string
    {
        $hash = $this->cache->get('conventionist.dummy_password_hash', fn (): string => $this->hashers->getPasswordHasher(User::class)->hash(bin2hex(random_bytes(16))));

        return $hash;
    }
}
