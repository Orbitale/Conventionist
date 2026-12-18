<?php

declare(strict_types=1);

namespace App\Account\Token;

use App\Entity\AccountToken;
use App\Entity\User;
use App\Security\Audit\AuditLogger;
use App\Security\Http\ApiProblemException;
use App\Security\RateLimit\RateLimitGuard;
use App\Security\Token\OpaqueToken;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Clock\ClockInterface;

/**
 * Jetons de compte à usage unique, stockés hachés (SEC-04). Les essais de jeton invalides sont
 * limités à 10 par heure et par adresse cliente (SEC-17).
 */
final readonly class AccountTokenManager
{
    public function __construct(
        private EntityManagerInterface $em,
        private ClockInterface $clock,
        private RateLimitGuard $rateLimit,
        private AuditLogger $audit,
    ) {
    }

    /**
     * Émet un jeton et renvoie sa valeur en clair (jamais conservée). Les jetons antérieurs du même
     * usage pour le même compte sont invalidés, sauf usage qui en admet plusieurs (`coexists()`).
     *
     * @param array<string, mixed> $payload
     */
    public function issue(AccountTokenPurpose $purpose, ?User $user, array $payload = []): string
    {
        $now = $this->clock->now();
        if (null !== $user && !$purpose->coexists()) {
            $this->invalidate($purpose, $user);
        }

        $plain = OpaqueToken::generate();
        $this->em->persist(new AccountToken($purpose, OpaqueToken::hash($plain), $user, $payload, $now, $now->add($purpose->lifetime())));
        $this->em->flush();

        return $plain;
    }

    /**
     * Consomme un jeton : renvoie le jeton s'il est valide (il ne resservira plus), sinon lève
     * 400 `invalid_token` — même erreur pour un jeton inconnu, expiré ou déjà utilisé.
     */
    public function consume(AccountTokenPurpose $purpose, #[\SensitiveParameter] string $plain): AccountToken
    {
        $token = $this->peek($purpose, $plain);

        // Usage unique garanti par la base, même sous concurrence.
        $updated = $this->em->getConnection()->executeStatement(
            'UPDATE account_token SET used_at = :now WHERE id = :id AND used_at IS NULL',
            ['now' => $this->clock->now()->format('Y-m-d H:i:s'), 'id' => $token->getId()->toRfc4122()],
        );
        if (1 !== $updated) {
            throw $this->invalid();
        }
        $this->em->refresh($token);

        return $token;
    }

    /**
     * Lit un jeton valide sans le consommer (aperçu avant l'action explicite).
     */
    public function peek(AccountTokenPurpose $purpose, #[\SensitiveParameter] string $plain): AccountToken
    {
        $this->rateLimit->ensureAvailable('invalid_link_token_ip', $this->rateLimit->clientKey());

        $token = OpaqueToken::isWellFormed($plain)
            ? $this->em->getRepository(AccountToken::class)->findOneBy(['tokenHash' => OpaqueToken::hash($plain), 'purpose' => $purpose])
            : null;
        if (null === $token || !$token->isUsable($this->clock->now()) || true === $token->getUser()?->isDeleted()) {
            throw $this->invalid();
        }

        return $token;
    }

    public function invalidate(AccountTokenPurpose $purpose, User $user): void
    {
        $this->em->createQuery('UPDATE '.AccountToken::class.' t SET t.usedAt = :now WHERE t.user = :user AND t.purpose = :purpose AND t.usedAt IS NULL')
            ->setParameter('now', $this->clock->now())
            ->setParameter('user', $user)
            ->setParameter('purpose', $purpose)
            ->execute();
    }

    /**
     * Invalide les jetons du même usage et du même compte émis après celui-ci.
     */
    public function invalidateIssuedAfter(AccountToken $token): void
    {
        $this->em->createQuery('UPDATE '.AccountToken::class.' t SET t.usedAt = :now WHERE t.user = :user AND t.purpose = :purpose AND t.usedAt IS NULL AND t.id > :id')
            ->setParameter('now', $this->clock->now())
            ->setParameter('user', $token->getUser())
            ->setParameter('purpose', $token->getPurpose())
            ->setParameter('id', $token->getId(), UuidType::NAME)
            ->execute();
    }

    /**
     * Efface les jetons d'un usage, contenu compris (mots de passe hachés des inscriptions).
     */
    public function forget(AccountTokenPurpose $purpose, User $user): void
    {
        $this->em->createQuery('DELETE FROM '.AccountToken::class.' t WHERE t.user = :user AND t.purpose = :purpose')
            ->setParameter('user', $user)->setParameter('purpose', $purpose)->execute();
    }

    /**
     * Contenus des jetons d'un usage, échus compris, du plus récent au plus ancien.
     *
     * @return list<array<string, mixed>>
     */
    public function payloads(AccountTokenPurpose $purpose, User $user): array
    {
        $tokens = $this->em->getRepository(AccountToken::class)->findBy(['user' => $user, 'purpose' => $purpose, 'usedAt' => null], ['id' => 'DESC']);

        return array_map(static fn (AccountToken $token): array => $token->getPayload(), $tokens);
    }

    public function invalidateAll(User $user): void
    {
        $this->em->createQuery('DELETE FROM '.AccountToken::class.' t WHERE t.user = :user')->setParameter('user', $user)->execute();
    }

    /**
     * Les jetons de vérification restent : ils portent les tentatives d'inscription, que reprend un
     * renvoi du lien. Ils disparaissent à la vérification, ou avec le compte jamais vérifié.
     */
    public function purgeExpired(): int
    {
        $count = $this->em->createQuery('DELETE FROM '.AccountToken::class.' t WHERE t.expiresAt < :limit AND t.purpose <> :verify')
            ->setParameter('verify', AccountTokenPurpose::VerifyEmail)
            ->setParameter('limit', $this->clock->now()->modify('-1 day'))
            ->execute();

        return $count;
    }

    private function invalid(): ApiProblemException
    {
        $this->rateLimit->tryConsume('invalid_link_token_ip', $this->rateLimit->clientKey());
        $this->audit->logFailure('token.invalid');

        return ApiProblemException::badRequest('invalid_token', 'Lien invalide, expiré ou déjà utilisé.');
    }
}
