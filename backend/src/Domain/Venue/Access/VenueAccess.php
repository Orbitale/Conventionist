<?php

declare(strict_types=1);

namespace App\Domain\Venue\Access;

use App\Entity\EventManager;
use App\Entity\User;
use App\Entity\Venue;
use App\Entity\VenueAuthorizedOrganizer;
use App\Entity\VenueManager;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Liens entre un compte et un lieu (FS §3.1), lus en base à chaque décision (SEC-02) :
 * gestionnaire (GL), organisateur autorisé (LIEU-11), gestionnaire d'un évènement accueilli (GE).
 *
 * Aucune mémoire entre deux appels : un droit retiré cesse de valoir immédiatement.
 */
final readonly class VenueAccess
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function isManager(Venue $venue, User $user): bool
    {
        return $this->exists(VenueManager::class, 'x.venue = :venue AND x.user = :user', $venue, $user);
    }

    public function isAuthorizedOrganizer(Venue $venue, User $user): bool
    {
        return $this->exists(VenueAuthorizedOrganizer::class, 'x.venue = :venue AND x.user = :user', $venue, $user);
    }

    /**
     * Vrai si le compte gère au moins un évènement accueilli par le lieu, quel que soit son état.
     */
    public function managesEventOf(Venue $venue, User $user): bool
    {
        return $this->exists(EventManager::class, 'e.venue = :venue AND x.user = :user', $venue, $user, 'JOIN x.event e');
    }

    /**
     * Lecture bornée du lieu (SEC-21) : GL, organisateur autorisé, GE d'un évènement du lieu.
     */
    public function canRead(Venue $venue, User $user): bool
    {
        return $this->isManager($venue, $user) || $this->isAuthorizedOrganizer($venue, $user) || $this->managesEventOf($venue, $user);
    }

    /**
     * Lieu sur lequel le compte peut créer ou rattacher un évènement (ROL-03) : GL ou organisateur
     * autorisé. Le rôle global (AD) et le cas du super-administrateur sont vérifiés par l'appelant.
     */
    public function canOrganizeOn(Venue $venue, User $user): bool
    {
        return $this->isManager($venue, $user) || $this->isAuthorizedOrganizer($venue, $user);
    }

    /**
     * @return list<User> gestionnaires du lieu, du plus ancien au plus récent
     */
    public function managers(Venue $venue): array
    {
        /** @var list<VenueManager> $rows */
        $rows = $this->em->createQueryBuilder()->select('m', 'u')->from(VenueManager::class, 'm')->join('m.user', 'u')
            ->where('m.venue = :venue')->setParameter('venue', $venue)
            ->orderBy('m.addedAt', 'ASC')->addOrderBy('m.id', 'ASC')->getQuery()->getResult();

        return array_map(static fn (VenueManager $m): User => $m->user, $rows);
    }

    /**
     * @param class-string $class
     */
    private function exists(string $class, string $where, Venue $venue, User $user, string $join = ''): bool
    {
        $dql = \sprintf('SELECT COUNT(x.id) FROM %s x %s WHERE %s', $class, $join, $where);

        return (int) $this->em->createQuery($dql)->setParameter('venue', $venue)->setParameter('user', $user)->getSingleScalarResult() > 0;
    }
}
