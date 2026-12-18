<?php

declare(strict_types=1);

namespace App\Domain\Venue\Account;

use App\Account\Deletion\AccountDeletionBlockerProvider;
use App\Account\Deletion\AccountDeletionHandler;
use App\Account\Deletion\DeletionBlocker;
use App\Account\Export\AccountDataExporter;
use App\Entity\StoredFile;
use App\Entity\User;
use App\Entity\VenueAuthorizedOrganizer;
use App\Entity\VenueManager;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Contribution du domaine « lieux » à la suppression d'un compte et à « Mes données » (CPT-06) :
 *  - blocage : le compte est le **dernier gestionnaire** d'un lieu ;
 *  - effets : ses rôles de gestionnaire et d'organisateur autorisé sont retirés, et il n'est plus
 *    cité comme auteur des fichiers qu'il a envoyés ;
 *  - export : les lieux qu'il gère et ceux où il est organisateur autorisé.
 */
final readonly class VenueAccountData implements AccountDeletionBlockerProvider, AccountDeletionHandler, AccountDataExporter
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function blockersFor(User $user): iterable
    {
        if ($this->em->getConnection()->isTransactionActive()) {
            // SEC-14 : pendant la suppression du compte, aucun autre gestionnaire ne peut être retiré.
            $this->em->getConnection()->executeQuery('SELECT v.id FROM venue v JOIN venue_manager m ON m.venue_id = v.id WHERE m.user_id = :user ORDER BY v.id FOR UPDATE OF v', ['user' => $user->getId()->toRfc4122()]);
        }
        foreach ($this->managed($user) as $row) {
            $others = (int) $this->em->createQuery(\sprintf('SELECT COUNT(m.id) FROM %s m WHERE m.venue = :venue AND m.user <> :user', VenueManager::class))
                ->setParameter('venue', $row->venue)->setParameter('user', $user)->getSingleScalarResult();
            if (0 === $others) {
                yield new DeletionBlocker('last_manager', 'venue', $row->venue->id->toRfc4122(), $row->venue->name);
            }
        }
    }

    public function onAccountDeletion(User $user): void
    {
        foreach ([VenueManager::class, VenueAuthorizedOrganizer::class] as $class) {
            foreach ($this->em->getRepository($class)->findBy(['user' => $user]) as $row) {
                $this->em->remove($row);
            }
        }
        $this->em->createQuery(\sprintf('UPDATE %s f SET f.uploadedBy = NULL WHERE f.uploadedBy = :user', StoredFile::class))->setParameter('user', $user)->execute();
    }

    public function section(): string
    {
        return 'venues';
    }

    public function export(User $user): array
    {
        $describe = static fn (VenueManager|VenueAuthorizedOrganizer $row): array => [
            'venueId' => $row->venue->id->toRfc4122(),
            'venueName' => $row->venue->name,
            'since' => $row->addedAt->format(\DATE_ATOM),
        ];
        /** @var list<VenueAuthorizedOrganizer> $organizer */
        $organizer = $this->em->createQueryBuilder()->select('o', 'v')->from(VenueAuthorizedOrganizer::class, 'o')->join('o.venue', 'v')
            ->where('o.user = :user')->setParameter('user', $user)->orderBy('o.addedAt', 'ASC')->getQuery()->getResult();

        return [
            'managerOf' => array_map($describe, $this->managed($user)),
            'authorizedOrganizerOf' => array_map($describe, $organizer),
        ];
    }

    /**
     * @return list<VenueManager>
     */
    private function managed(User $user): array
    {
        /** @var list<VenueManager> $rows */
        $rows = $this->em->createQueryBuilder()->select('m', 'v')->from(VenueManager::class, 'm')->join('m.venue', 'v')
            ->where('m.user = :user')->setParameter('user', $user)->orderBy('m.addedAt', 'ASC')->getQuery()->getResult();

        return $rows;
    }
}
