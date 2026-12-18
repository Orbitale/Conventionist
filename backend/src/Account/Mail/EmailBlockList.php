<?php

declare(strict_types=1);

namespace App\Account\Mail;

use App\Entity\EmailBlock;
use App\Security\Token\SecretKey;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Liste « ne plus recevoir d'e-mail de cette instance » (SEC-29), par empreinte d'adresse. Le lien
 * de désinscription porte un jeton signé sans état : l'empreinte de l'adresse et sa signature.
 */
final readonly class EmailBlockList
{
    public function __construct(private EntityManagerInterface $em, private SecretKey $secretKey, private ClockInterface $clock)
    {
    }

    public function isBlocked(string $canonicalEmail): bool
    {
        return null !== $this->em->find(EmailBlock::class, $this->hash($canonicalEmail));
    }

    public function block(string $canonicalEmail): void
    {
        $this->blockHash($this->hash($canonicalEmail));
    }

    public function unsubscribeToken(string $canonicalEmail): string
    {
        $hash = $this->hash($canonicalEmail);

        return $hash.'.'.$this->secretKey->fingerprint('email-unsubscribe', $hash);
    }

    /**
     * @return bool faux si le jeton n'est pas authentique
     */
    public function blockByToken(#[\SensitiveParameter] string $token): bool
    {
        [$hash, $signature] = explode('.', $token, 2) + [1 => ''];
        if (1 !== preg_match('/^[a-f0-9]{64}$/', $hash) || !hash_equals($this->secretKey->fingerprint('email-unsubscribe', $hash), $signature)) {
            return false;
        }
        $this->blockHash($hash);

        return true;
    }

    public function hash(string $canonicalEmail): string
    {
        return $this->secretKey->fingerprint('email-address', $canonicalEmail);
    }

    private function blockHash(string $hash): void
    {
        $this->em->getConnection()->executeStatement(
            'INSERT INTO email_block (email_hash, created_at) VALUES (:hash, :at) ON CONFLICT (email_hash) DO NOTHING',
            ['hash' => $hash, 'at' => $this->clock->now()->format('Y-m-d H:i:s')],
        );
    }
}
