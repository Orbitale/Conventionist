<?php

declare(strict_types=1);

namespace App\Account\Totp;

use App\Entity\TotpCredential;
use App\Entity\User;
use App\Security\Doctrine\Transaction;
use App\Security\Token\SecretKey;
use Doctrine\ORM\EntityManagerInterface;
use OTPHP\TOTP;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Second facteur TOTP (SEC-26, CPT-10) : secret chiffré au repos, 10 codes de secours à usage
 * unique stockés hachés, un même code TOTP n'est accepté qu'une fois.
 */
final class TotpManager implements ResetInterface
{
    public const int RECOVERY_CODES = 10;
    private const int PERIOD = 30;
    private const string KEY_USAGE = 'totp-secret';

    /** @var array<string, bool> état « actif » par compte, pour la durée de la requête */
    private array $enabled = [];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $clock,
        private readonly SecretKey $secretKey,
    ) {
    }

    public function isEnabled(User $user): bool
    {
        return $this->enabled[$user->getId()->toRfc4122()] ??= true === $this->find($user)?->isEnabled();
    }

    /**
     * Démarre l'activation : génère un secret, non actif tant qu'un code n'a pas été confirmé.
     *
     * @return array{secret: string, uri: string}
     */
    public function begin(User $user, string $issuer): array
    {
        $existing = $this->find($user);
        if (null !== $existing) {
            if ($existing->isEnabled()) {
                throw new \LogicException('Le second facteur est déjà actif.');
            }
            $this->em->remove($existing);
            $this->em->flush();
        }

        $totp = TOTP::generate($this->clock);
        $totp->setLabel('' === $user->getEmail() ? 'compte' : $user->getEmail());
        $totp->setIssuer('' === trim($issuer) ? 'Conventionist' : str_replace(':', ' ', $issuer));

        $this->em->persist(new TotpCredential($user, $this->secretKey->encrypt(self::KEY_USAGE, $totp->getSecret()), $this->clock->now()));
        $this->em->flush();

        return ['secret' => $totp->getSecret(), 'uri' => $totp->getProvisioningUri()];
    }

    /**
     * Confirme l'activation par un premier code.
     *
     * @return list<string>|null les codes de secours, affichés cette seule fois ; nul si le code est faux
     */
    public function enable(User $user, string $code): ?array
    {
        $codes = $this->locked($user, function (TotpCredential $credential) use ($code): ?array {
            if ($credential->isEnabled() || !$this->verifyTotp($credential, $code)) {
                return null;
            }
            $codes = [];
            $hashes = [];
            for ($i = 0; $i < self::RECOVERY_CODES; ++$i) {
                $codes[] = $plain = self::generateRecoveryCode();
                $hashes[] = $this->hashRecoveryCode($plain);
            }
            $credential->enable($this->clock->now(), $hashes);

            return $codes;
        });
        $this->reset();

        return $codes;
    }

    public function disable(User $user): void
    {
        $credential = $this->find($user);
        if (null !== $credential) {
            $this->em->remove($credential);
            $this->em->flush();
        }
        $this->reset();
    }

    /**
     * Vérifie un code TOTP ou un code de secours (consommé) pour un compte au second facteur actif.
     */
    public function verify(User $user, #[\SensitiveParameter] string $code): bool
    {
        $code = trim($code);

        return true === $this->locked($user, fn (TotpCredential $credential): bool => $credential->isEnabled() && (1 === preg_match('/^\d{6}$/', $code)
            ? $this->verifyTotp($credential, $code)
            : $credential->consumeRecoveryCode($this->hashRecoveryCode($code))));
    }

    /**
     * Usage unique garanti par la base (SEC-26) : le second facteur est relu sous verrou de ligne,
     * deux requêtes simultanées présentant le même code se suivent donc.
     *
     * @template T
     *
     * @param callable(TotpCredential): T $work
     *
     * @return T|null nul si le compte n'a pas de second facteur
     */
    private function locked(User $user, callable $work): mixed
    {
        $credential = $this->find($user);
        if (null === $credential) {
            return null;
        }

        return Transaction::run($this->em, function () use ($credential, $work): mixed {
            if (false === $this->em->getConnection()->fetchOne('SELECT id FROM totp_credential WHERE id = :id FOR UPDATE', ['id' => $credential->getId()->toRfc4122()])) {
                return null; // Second facteur retiré entre-temps.
            }
            $this->em->refresh($credential);

            return $work($credential);
        });
    }

    public function remainingRecoveryCodes(User $user): int
    {
        return \count($this->find($user)?->getRecoveryCodeHashes() ?? []);
    }

    public function reset(): void
    {
        $this->enabled = [];
    }

    private function find(User $user): ?TotpCredential
    {
        return $this->em->getRepository(TotpCredential::class)->findOneBy(['user' => $user]);
    }

    private function verifyTotp(TotpCredential $credential, string $code): bool
    {
        $secret = $this->secretKey->decrypt(self::KEY_USAGE, $credential->getEncryptedSecret());
        if (null === $secret || '' === $secret || 1 !== preg_match('/^\d{6}$/', $code)) {
            return false;
        }

        $totp = TOTP::createFromSecret($secret, $this->clock);
        $now = $this->clock->now()->getTimestamp();
        // Tolérance d'un pas avant et après ; un pas déjà utilisé n'est jamais réaccepté.
        foreach ([0, -1, 1] as $offset) {
            $timestamp = $now + $offset * self::PERIOD;
            if ($timestamp < 0) {
                continue;
            }
            $step = intdiv($timestamp, self::PERIOD);
            if (hash_equals($totp->at($timestamp), $code)) {
                if (null !== $credential->getLastUsedTimestep() && $step <= $credential->getLastUsedTimestep()) {
                    return false;
                }
                $credential->setLastUsedTimestep($step);

                return true;
            }
        }

        return false;
    }

    private function hashRecoveryCode(#[\SensitiveParameter] string $code): string
    {
        return $this->secretKey->fingerprint('totp-recovery', strtoupper(str_replace(['-', ' '], '', $code)));
    }

    private static function generateRecoveryCode(): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $code = '';
        for ($i = 0; $i < 12; ++$i) {
            $code .= $alphabet[random_int(0, 31)];
        }

        return substr($code, 0, 4).'-'.substr($code, 4, 4).'-'.substr($code, 8, 4);
    }
}
