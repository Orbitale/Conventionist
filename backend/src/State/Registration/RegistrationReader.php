<?php

declare(strict_types=1);

namespace App\State\Registration;

use App\Domain\Schedule\Seats;
use App\Entity\Enum\RegistrationStatus;
use App\Entity\Event;
use App\Entity\Registration;
use App\Entity\RegistrationBlock;
use App\Entity\RegistrationCompanion;
use App\Entity\Session;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Lectures communes des inscriptions. Une **personne** est une adresse canonique : celle de son
 * compte, ou celle d'une inscription sans compte (INS-04, INS-11). Les ajouts manuels n'ont ni
 * compte ni adresse : ils n'appartiennent à personne (SEC-22).
 *
 * « Active » : confirmée, ou à confirmer dont l'échéance n'est pas passée (INS-02).
 */
final readonly class RegistrationReader
{
    public function __construct(private EntityManagerInterface $em, private ClockInterface $clock)
    {
    }

    public function isActive(Registration $registration): bool
    {
        return RegistrationStatus::Confirmed === $registration->status || (RegistrationStatus::Pending === $registration->status && !$this->isExpired($registration));
    }

    public function isExpired(Registration $registration): bool
    {
        return RegistrationStatus::Pending === $registration->status && null !== $registration->confirmBefore && $registration->confirmBefore <= $this->clock->now();
    }

    /**
     * Adresse de la personne inscrite ; nulle pour un ajout manuel ou un compte supprimé.
     */
    public function email(Registration $registration): ?string
    {
        if (null !== $registration->user) {
            return $registration->user->isDeleted() ? null : $registration->user->getEmail();
        }

        return $registration->emailCanonical;
    }

    /**
     * Inscriptions de cette personne à cette séance, hors annulées ; y compris une demande échue,
     * qui ne compte plus mais occupe encore l'unicité en base.
     *
     * @return list<Registration>
     */
    public function ofPersonOnSession(Session $session, string $email): array
    {
        /** @var list<Registration> $registrations */
        $registrations = $this->person($email)
            ->andWhere('r.session = :session AND r.status IN (:open)')
            ->setParameter('session', $session)->setParameter('open', [RegistrationStatus::Pending, RegistrationStatus::Confirmed])
            ->orderBy('r.createdAt', 'ASC')
            ->getQuery()->getResult();

        return $registrations;
    }

    /**
     * Inscriptions actives de cette personne dans un évènement, chronologiques.
     *
     * @return list<Registration>
     */
    public function activeOfPerson(Event $event, string $email, ?Registration $except = null): array
    {
        $qb = $this->person($email)->andWhere('s.event = :event')->setParameter('event', $event)->orderBy('s.startsAt', 'ASC')->addOrderBy('r.id', 'ASC');
        $this->onlyActive($qb);
        if (null !== $except) {
            $qb->andWhere('r <> :except')->setParameter('except', $except);
        }
        /** @var list<Registration> $registrations */
        $registrations = $qb->getQuery()->getResult();

        return $registrations;
    }

    public function isBlocked(Event $event, string $email): bool
    {
        return 0 < (int) $this->em->createQuery(\sprintf('SELECT COUNT(b.id) FROM %s b LEFT JOIN b.user u WHERE b.event = :event AND (b.emailCanonical = :email OR u.email = :email)', RegistrationBlock::class))
            ->setParameters(['event' => $event, 'email' => $email])->getSingleScalarResult();
    }

    /**
     * Places retenues par des demandes à confirmer non échues (INS-11).
     */
    public function pendingSeats(Session $session): int
    {
        return (int) $this->em->createQuery(\sprintf('SELECT COALESCE(SUM(r.partySize), 0) FROM %s r WHERE r.session = :session AND r.status = :pending AND r.confirmBefore > :now', Registration::class))
            ->setParameter('session', $session)->setParameter('pending', RegistrationStatus::Pending)
            ->setParameter('now', $this->clock->now(), Types::DATETIMETZ_IMMUTABLE)->getSingleScalarResult();
    }

    /**
     * Places simultanées permises à une personne (EVT-05, INS-11).
     */
    public static function maxSeats(Event $event): int
    {
        return $event->maxConcurrentSeats ?? Seats::DEFAULT_GROUP_SIZE;
    }

    /**
     * @param list<Registration> $registrations
     *
     * @return array<string, list<string>> noms des accompagnants, par inscription
     */
    public function companions(array $registrations): array
    {
        if ([] === $registrations) {
            return [];
        }
        $names = [];
        foreach ($this->em->getRepository(RegistrationCompanion::class)->findBy(['registration' => $registrations], ['position' => 'ASC', 'id' => 'ASC']) as $companion) {
            $names[$companion->registration->id->toRfc4122()][] = $companion->name;
        }

        return $names;
    }

    /**
     * Restreint une requête d'alias `r` aux inscriptions actives.
     */
    public function onlyActive(QueryBuilder $qb): void
    {
        $qb->andWhere('r.status = :confirmed OR (r.status = :pending AND r.confirmBefore > :now)')
            ->setParameter('confirmed', RegistrationStatus::Confirmed)->setParameter('pending', RegistrationStatus::Pending)
            ->setParameter('now', $this->clock->now(), Types::DATETIMETZ_IMMUTABLE);
    }

    /**
     * Écarte les demandes échues, jamais confirmées, d'une requête d'alias `r`.
     */
    public function withoutExpired(QueryBuilder $qb): void
    {
        $qb->andWhere('r.status <> :unconfirmed OR r.confirmBefore > :limit')
            ->setParameter('unconfirmed', RegistrationStatus::Pending)->setParameter('limit', $this->clock->now(), Types::DATETIMETZ_IMMUTABLE);
    }

    /**
     * Le compte a-t-il une inscription, quel que soit son état, dans cet évènement ?
     */
    public function isRegistrant(Event $event, Uuid $userId): bool
    {
        return 0 < (int) $this->em->createQuery(\sprintf('SELECT COUNT(r.id) FROM %s r JOIN r.session s WHERE s.event = :event AND IDENTITY(r.user) = :user', Registration::class))
            ->setParameters(['event' => $event, 'user' => $userId->toRfc4122()])->getSingleScalarResult();
    }

    private function person(string $email): QueryBuilder
    {
        return $this->em->createQueryBuilder()
            ->select('r', 's', 'u')->from(Registration::class, 'r')->join('r.session', 's')->leftJoin('r.user', 'u')
            ->where('u.email = :email OR r.emailCanonical = :email')->setParameter('email', $email);
    }
}
