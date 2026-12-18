<?php

declare(strict_types=1);

namespace App\Security\SignedLink;

use App\Entity\Enum\SignedLinkPurpose;
use App\Entity\Registration;
use App\Entity\SignedLink;
use App\Entity\Volunteer;
use App\Security\Http\ApiProblemException;
use App\Security\RateLimit\RateLimitGuard;
use App\Security\Token\OpaqueToken;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;

/**
 * Liens signés des actions sans compte (SEC-17) : jeton de 256 bits aléatoires, stocké haché, lié à
 * **un** objet (inscription ou candidature) et à **un** usage (confirmer / gérer).
 *
 *     $token = $links->issue($registration, SignedLinkPurpose::Confirm, $clock->now()->modify('+15 minutes'));
 *     // … e-mail avec SiteLinks::page($locale, 'link/…', $token)
 *     $link = $links->resolve($token, SignedLinkPurpose::Confirm);   // 400 invalid_token sinon
 *     $links->consume($link);                                         // usage unique
 *
 * Émettre un lien révoque le précédent du même objet et du même usage (« renvoyer un nouveau lien »
 * invalide l'ancien). Les essais de jeton invalides sont limités à 10 par heure et par adresse
 * cliente. Le jeton en clair n'est jamais stocké ni journalisé.
 */
#[Autoconfigure(public: true)]
final readonly class SignedLinks
{
    public function __construct(
        private EntityManagerInterface $em,
        private ClockInterface $clock,
        private RateLimitGuard $rateLimit,
    ) {
    }

    /**
     * @return string le jeton en clair, à placer dans le fragment du lien
     */
    public function issue(Registration|Volunteer $object, SignedLinkPurpose $purpose, \DateTimeImmutable $expiresAt): string
    {
        $this->revoke($object, $purpose, false);

        $token = OpaqueToken::generate();
        $link = new SignedLink(OpaqueToken::hash($token), $purpose, $expiresAt, $this->clock->now());
        if ($object instanceof Registration) {
            $link->registration = $object;
        } else {
            $link->volunteer = $object;
        }
        $link->lastSentAt = $this->clock->now();
        $this->em->persist($link);
        $this->em->flush();

        return $token;
    }

    /**
     * Lien valide désigné par ce jeton pour cet usage.
     *
     * @throws ApiProblemException 400 `invalid_token` (inconnu, autre usage, expiré, révoqué, déjà
     *                             utilisé — sans distinction) ; 429 au-delà de 10 essais invalides
     */
    public function resolve(#[\SensitiveParameter] string $token, SignedLinkPurpose $purpose): SignedLink
    {
        $clientKey = $this->rateLimit->clientKey();
        $this->rateLimit->ensureAvailable('invalid_link_token_ip', $clientKey);

        $link = OpaqueToken::isWellFormed($token)
            ? $this->em->getRepository(SignedLink::class)->findOneBy(['tokenHash' => OpaqueToken::hash($token)])
            : null;

        if (null === $link || $link->purpose !== $purpose || !$this->isUsable($link)) {
            $this->rateLimit->tryConsume('invalid_link_token_ip', $clientKey);

            throw ApiProblemException::badRequest('invalid_token', 'Lien invalide, expiré ou déjà utilisé.');
        }

        return $link;
    }

    /**
     * Marque un lien de confirmation comme utilisé (usage unique).
     */
    public function consume(SignedLink $link): void
    {
        $link->usedAt = $this->clock->now();
        $this->em->flush();
    }

    /**
     * Révoque les liens d'un objet : à l'annulation, au rattachement à un compte, sur demande.
     *
     * @param SignedLinkPurpose|null $purpose nul = tous les usages
     */
    public function revoke(Registration|Volunteer $object, ?SignedLinkPurpose $purpose = null, bool $flush = true): void
    {
        $criteria = [$object instanceof Registration ? 'registration' : 'volunteer' => $object, 'revokedAt' => null];
        if (null !== $purpose) {
            $criteria['purpose'] = $purpose;
        }
        $now = $this->clock->now();
        foreach ($this->em->getRepository(SignedLink::class)->findBy($criteria) as $link) {
            $link->revokedAt = $now;
        }
        if ($flush) {
            $this->em->flush();
        }
    }

    public function isUsable(SignedLink $link): bool
    {
        return null === $link->revokedAt
            && $this->clock->now() < $link->expiresAt
            && (SignedLinkPurpose::Confirm !== $link->purpose || null === $link->usedAt);
    }

    /**
     * Supprime les liens expirés ou révoqués depuis plus de 30 jours (tâche périodique).
     */
    public function purge(): int
    {
        return (int) $this->em->createQuery('DELETE FROM '.SignedLink::class.' l WHERE l.expiresAt < :limit OR l.revokedAt < :limit')
            ->setParameter('limit', $this->clock->now()->modify('-30 days'))
            ->execute();
    }
}
