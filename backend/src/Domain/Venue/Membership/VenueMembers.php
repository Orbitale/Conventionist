<?php

declare(strict_types=1);

namespace App\Domain\Venue\Membership;

use App\Account\Invitation\InvitationManager;
use App\Account\Mail\MailTemplate;
use App\Account\Mail\TransactionalMailer;
use App\Domain\Venue\Access\VenueAccess;
use App\Domain\Venue\Audit\VenueAudit;
use App\Entity\User;
use App\Entity\Venue;
use App\Entity\VenueAuthorizedOrganizer;
use App\Entity\VenueManager;
use App\Security\Demo\DemoMode;
use App\Security\Doctrine\Transaction;
use App\Security\Http\ApiProblemException;
use App\Security\Http\DenialReason;
use App\Security\Voter\SuperAdminOverride;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Gestionnaires et organisateurs autorisés d'un lieu (LIEU-07, LIEU-11, ROL-04).
 *
 * Invariants garantis en transaction, sous verrou de ligne du lieu (SEC-14) : un lieu garde au
 * moins un gestionnaire ; il n'en a jamais plus de 20 ; un gestionnaire ajouté depuis moins de
 * 7 jours n'en retire pas un plus ancien.
 */
final readonly class VenueMembers
{
    public const int MAX_MANAGERS = 20;
    public const string SENIORITY = 'P7D';

    public function __construct(
        private EntityManagerInterface $em,
        private VenueAccess $access,
        private VenueAudit $audit,
        private TransactionalMailer $mailer,
        private ClockInterface $clock,
        private SuperAdminOverride $superAdmin,
        private InvitationManager $invitations,
        private DemoMode $demo,
    ) {
    }

    /**
     * Donne le rôle de gestionnaire (acceptation d'une invitation, création ou duplication du lieu).
     * Sans effet si le compte l'est déjà. À appeler dans une transaction.
     */
    public function addManager(Venue $venue, User $user, ?User $actor = null): void
    {
        $this->lock($venue);
        if ($this->access->isManager($venue, $user)) {
            return;
        }
        if ($this->count(VenueManager::class, $venue) >= self::MAX_MANAGERS) {
            throw ApiProblemException::conflict('manager_limit', 'Un lieu a au plus 20 gestionnaires.', ['limit' => self::MAX_MANAGERS]);
        }
        $manager = new VenueManager($venue, $user, $this->clock->now());
        $this->em->persist($manager);
        $this->audit->log('venue.manager.added', $venue, $manager, ['userId' => $user->getId()->toRfc4122(), 'name' => $user->getDisplayName()], $actor ?? $user);
    }

    public function addOrganizer(Venue $venue, User $user, ?User $actor = null): void
    {
        $this->lock($venue);
        if ($this->access->isAuthorizedOrganizer($venue, $user)) {
            return;
        }
        if ($this->count(VenueAuthorizedOrganizer::class, $venue) >= self::MAX_MANAGERS) {
            throw ApiProblemException::conflict('manager_limit', 'Un lieu a au plus 20 organisateurs autorisés.', ['limit' => self::MAX_MANAGERS]);
        }
        $organizer = new VenueAuthorizedOrganizer($venue, $user, $this->clock->now());
        $this->em->persist($organizer);
        $this->audit->log('venue.organizer.added', $venue, $organizer, ['userId' => $user->getId()->toRfc4122(), 'name' => $user->getDisplayName()], $actor ?? $user);
    }

    /**
     * Retire un gestionnaire. `$actor` nul : action du système (suppression de compte).
     *
     * @throws ApiProblemException 409 `last_manager`, `manager_too_recent`
     */
    public function removeManager(VenueManager $manager, ?User $actor, bool $enforceSeniority = true): void
    {
        $venue = $manager->venue;
        $removed = $manager->user;
        $recipients = [];
        $this->assertRemovable($removed, $actor);

        Transaction::run($this->em, function () use ($manager, $removed, $venue, $actor, $enforceSeniority, &$recipients): void {
            $this->lock($venue);
            // Relu sous verrou : un retrait concurrent a pu passer entre-temps.
            /** @var list<VenueManager> $rows */
            $rows = $this->em->createQueryBuilder()->select('m')->from(VenueManager::class, 'm')->where('m.venue = :venue')->setParameter('venue', $venue)->getQuery()->getResult();
            $ids = array_map(static fn (VenueManager $m): string => $m->id->toRfc4122(), $rows);
            if (!\in_array($manager->id->toRfc4122(), $ids, true)) {
                throw new NotFoundHttpException('Not Found');
            }
            $own = null === $actor ? null : array_find($rows, static fn (VenueManager $m): bool => $m->user->getId()->equals($actor->getId()));
            if (null !== $actor && null === $own && !$this->superAdmin->applies($actor)) {
                // L'auteur vient lui-même d'être retiré : il n'a plus aucun droit sur le lieu.
                throw new NotFoundHttpException('Not Found');
            }
            if (\count($rows) <= 1) {
                throw ApiProblemException::conflict('last_manager', 'Le dernier gestionnaire d\'un lieu ne peut pas être retiré.');
            }
            if ($enforceSeniority && null !== $own && $own->addedAt > $this->clock->now()->sub(new \DateInterval(self::SENIORITY)) && $manager->addedAt < $own->addedAt) {
                throw ApiProblemException::conflict('manager_too_recent', 'Un gestionnaire ajouté depuis moins de 7 jours ne peut pas en retirer un plus ancien.');
            }
            $recipients = array_map(static fn (VenueManager $m): User => $m->user, $rows);
            $this->em->remove($manager);
            $this->invitations->revokeSentBy($removed, $venue);
        });

        $this->audit->log('venue.manager.removed', $venue, $manager, ['userId' => $removed->getId()->toRfc4122(), 'name' => $removed->getDisplayName()], $actor);
        $this->notify($recipients, 'manager_removed', $venue, $removed, $actor);
    }

    public function removeOrganizer(VenueAuthorizedOrganizer $organizer, ?User $actor): void
    {
        $venue = $organizer->venue;
        $removed = $organizer->user;
        $this->assertRemovable($removed, $actor);
        Transaction::run($this->em, function () use ($organizer, $venue): void {
            $this->lock($venue);
            $this->em->remove($organizer);
        });

        $this->audit->log('venue.organizer.removed', $venue, $organizer, ['userId' => $removed->getId()->toRfc4122(), 'name' => $removed->getDisplayName()], $actor);
        $this->notify([...$this->access->managers($venue), $removed], 'organizer_removed', $venue, $removed, $actor);
    }

    /**
     * DEMO-03 : un visiteur de la démonstration ne retire pas un autre compte de démonstration.
     */
    private function assertRemovable(User $removed, ?User $actor): void
    {
        if (null !== $actor && $this->demo->locks($removed) && !$removed->getId()->equals($actor->getId())) {
            throw ApiProblemException::forbidden(DenialReason::DEMO_LOCKED, 'Un compte de démonstration ne peut pas être retiré.');
        }
    }

    /**
     * @return list<VenueManager>
     */
    public function managerRows(Venue $venue): array
    {
        /** @var list<VenueManager> $rows */
        $rows = $this->em->createQueryBuilder()->select('m', 'u')->from(VenueManager::class, 'm')->join('m.user', 'u')
            ->where('m.venue = :venue')->setParameter('venue', $venue)->orderBy('m.addedAt', 'ASC')->addOrderBy('m.id', 'ASC')->getQuery()->getResult();

        return $rows;
    }

    /**
     * Tous les gestionnaires sont prévenus de chaque retrait (ROL-04), ainsi que la personne
     * retirée ; jamais l'auteur de l'action.
     *
     * @param list<User> $recipients
     */
    private function notify(array $recipients, string $template, Venue $venue, User $removed, ?User $actor): void
    {
        $sent = [];
        foreach ($recipients as $recipient) {
            $key = $recipient->getId()->toRfc4122();
            if (isset($sent[$key]) || !$recipient->isActive() || (null !== $actor && $recipient->getId()->equals($actor->getId()))) {
                continue;
            }
            $sent[$key] = true;
            $this->mailer->toAccount($recipient, new MailTemplate($template, ['object' => TransactionalMailer::objectName($venue->name), 'name' => $removed->getDisplayName()], domain: 'emails_venue'));
        }
    }

    /**
     * @param class-string $class
     */
    private function count(string $class, Venue $venue): int
    {
        return (int) $this->em->createQuery(\sprintf('SELECT COUNT(x.id) FROM %s x WHERE x.venue = :venue', $class))->setParameter('venue', $venue)->getSingleScalarResult();
    }

    /**
     * Verrou du lieu : à prendre avant de lire ou de changer ses membres.
     */
    public function lock(Venue $venue): void
    {
        $connection = $this->em->getConnection();
        if ($connection->isTransactionActive()) {
            $connection->executeQuery('SELECT id FROM venue WHERE id = :id FOR UPDATE', ['id' => $venue->id->toRfc4122()]);
        }
    }
}
