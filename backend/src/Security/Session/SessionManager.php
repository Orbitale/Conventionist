<?php

declare(strict_types=1);

namespace App\Security\Session;

use App\Account\Session\Transport;
use App\Entity\AuthSession;
use App\Entity\User;
use App\Security\Token\OpaqueToken;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Sessions par jeton opaque (SEC-11) : création, lecture par jeton, révocations.
 */
final readonly class SessionManager
{
    public function __construct(private EntityManagerInterface $em, private ClockInterface $clock)
    {
    }

    /**
     * Ouvre une session et renvoie le jeton en clair, qui n'est conservé nulle part.
     *
     * @return array{AuthSession, string}
     */
    public function open(User $user, Transport $transport, string $device): array
    {
        $now = $this->clock->now();

        // 20 sessions actives au plus : les plus anciennes sont révoquées.
        $active = $this->activeSessions($user);
        foreach (\array_slice($active, SessionPolicy::MAX_ACTIVE_SESSIONS - 1) as $oldest) {
            $oldest->revoke($now);
        }

        $token = OpaqueToken::generate();
        $session = new AuthSession($user, OpaqueToken::hash($token), $transport, self::describeDevice($device), $now);
        $this->em->persist($session);
        $this->em->flush();

        return [$session, $token];
    }

    /**
     * Session valide correspondant au jeton présenté, ou nul (inconnu, révoqué, expiré, compte
     * inactif). Met à jour la dernière activité.
     */
    public function findValid(#[\SensitiveParameter] string $token): ?AuthSession
    {
        if (!OpaqueToken::isWellFormed($token)) {
            return null;
        }

        $session = $this->em->getRepository(AuthSession::class)->findOneBy(['tokenHash' => OpaqueToken::hash($token)]);
        $now = $this->clock->now();
        if (null === $session || !SessionPolicy::isValid($session, $now)) {
            return null;
        }

        if ($now->getTimestamp() - $session->getLastActiveAt()->getTimestamp() >= SessionPolicy::TOUCH_INTERVAL_SECONDS) {
            $session->touch($now);
            // Écriture directe : ne valide aucune autre modification en attente dans l'unité de travail.
            $this->em->getConnection()->update('auth_session', ['last_active_at' => $now->format('Y-m-d H:i:s')], ['id' => $session->getId()->toRfc4122()]);
            $this->em->refresh($session);
        }

        return $session;
    }

    /**
     * Révoque la session dont le jeton a cette empreinte, si elle existe (déconnexion faite hors
     * ligne : le client n'a gardé que l'empreinte). Sans effet et sans erreur sinon.
     */
    public function revokeByTokenHash(string $tokenHash): void
    {
        $session = $this->em->getRepository(AuthSession::class)->findOneBy(['tokenHash' => $tokenHash]);
        if (null !== $session && !$session->isRevoked()) {
            $this->revoke($session);
        }
    }

    /**
     * @return list<AuthSession> sessions valides, de la plus récemment active à la plus ancienne
     */
    public function activeSessions(User $user): array
    {
        $now = $this->clock->now();
        $sessions = $this->em->getRepository(AuthSession::class)->findBy(['user' => $user, 'revokedAt' => null], ['lastActiveAt' => 'DESC', 'id' => 'DESC']);

        return array_values(array_filter($sessions, static fn (AuthSession $s): bool => SessionPolicy::isValid($s, $now)));
    }

    public function revoke(AuthSession $session): void
    {
        $session->revoke($this->clock->now());
        $this->em->flush();
    }

    /**
     * Révoque toutes les sessions du compte, sauf éventuellement celle en cours.
     */
    public function revokeAll(User $user, ?AuthSession $except = null): int
    {
        $qb = $this->em->createQueryBuilder()
            ->update(AuthSession::class, 's')
            ->set('s.revokedAt', ':now')
            ->where('s.user = :user')
            ->andWhere('s.revokedAt IS NULL')
            ->setParameter('now', $this->clock->now())
            ->setParameter('user', $user);
        if (null !== $except) {
            $qb->andWhere('s.id != :except')->setParameter('except', $except->getId(), 'uuid');
        }

        $count = $qb->getQuery()->execute();
        // Les sessions déjà chargées doivent refléter la révocation.
        foreach ($this->em->getUnitOfWork()->getIdentityMap()[AuthSession::class] ?? [] as $loaded) {
            if ($loaded instanceof AuthSession && $loaded !== $except && $loaded->getUser() === $user) {
                $this->em->refresh($loaded);
            }
        }

        return $count;
    }

    public static function describeDevice(string $userAgent): string
    {
        $clean = trim((string) preg_replace('/[^\x20-\x7E]+/', ' ', $userAgent));

        return '' === $clean ? 'inconnu' : mb_substr($clean, 0, 120);
    }
}
