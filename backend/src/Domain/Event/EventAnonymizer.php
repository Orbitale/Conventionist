<?php

declare(strict_types=1);

namespace App\Domain\Event;

use App\Entity\Event;
use App\Entity\Proposal;
use App\Entity\Registration;
use App\Entity\RegistrationBlock;
use App\Entity\RegistrationCompanion;
use App\Entity\Session;
use App\Entity\SessionCancellationRequest;
use App\Entity\ShiftWish;
use App\Entity\Volunteer;
use App\Entity\VolunteerAvailability;
use App\Entity\VolunteerRequest;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;

/**
 * EVT-13 : remplace noms, e-mails, téléphones, accompagnants, messages, disponibilités et notes des
 * inscriptions et candidatures d'un évènement ; les compteurs (effectifs, états, affectations) sont
 * conservés. Les adresses bloquées sont effacées, comme les textes libres des demandes et
 * propositions, qui peuvent nommer des personnes. Sans retour. Sert à l'action d'un gestionnaire et à l'anonymisation automatique.
 */
final readonly class EventAnonymizer
{
    public const string ANONYMOUS = 'Anonyme';

    public function __construct(private EntityManagerInterface $em)
    {
    }

    /**
     * À appeler dans une transaction.
     *
     * @return array{registrations: int, volunteers: int}
     */
    public function anonymize(Event $event, \DateTimeImmutable $now): array
    {
        $sessions = \sprintf('SELECT s.id FROM %s s WHERE s.event = :event', Session::class);
        $this->em->createQuery(\sprintf('DELETE FROM %s c WHERE c.registration IN (SELECT r.id FROM %s r WHERE r.session IN (%s))', RegistrationCompanion::class, Registration::class, $sessions))
            ->setParameter('event', $event)->execute();
        $registrations = (int) $this->em->createQuery(\sprintf('UPDATE %s r SET r.name = :anonymous, r.user = NULL, r.emailCanonical = NULL, r.manualContact = NULL, r.cancellationReason = NULL, r.anonymizedAt = :now WHERE r.anonymizedAt IS NULL AND r.session IN (%s)', Registration::class, $sessions))
            ->setParameters(['event' => $event, 'anonymous' => self::ANONYMOUS])->setParameter('now', $now, Types::DATETIMETZ_IMMUTABLE)->execute();

        $volunteersOfEvent = \sprintf('SELECT v.id FROM %s v WHERE v.event = :event', Volunteer::class);
        $this->em->createQuery(\sprintf('DELETE FROM %s a WHERE a.volunteer IN (%s)', VolunteerAvailability::class, $volunteersOfEvent))->setParameter('event', $event)->execute();
        $this->em->createQuery(\sprintf('UPDATE %s w SET w.comment = NULL WHERE w.volunteer IN (%s)', ShiftWish::class, $volunteersOfEvent))->setParameter('event', $event)->execute();
        $volunteers = (int) $this->em->createQuery(\sprintf('UPDATE %s v SET v.name = :anonymous, v.user = NULL, v.emailCanonical = NULL, v.phone = NULL, v.skills = NULL, v.message = NULL, v.availabilityComment = NULL, v.internalNotes = NULL, v.decisionMessage = NULL, v.anonymizedAt = :now WHERE v.anonymizedAt IS NULL AND v.event = :event', Volunteer::class))
            ->setParameters(['event' => $event, 'anonymous' => self::ANONYMOUS])->setParameter('now', $now, Types::DATETIMETZ_IMMUTABLE)->execute();

        $this->em->createQuery(\sprintf('DELETE FROM %s b WHERE b.event = :event', RegistrationBlock::class))->setParameter('event', $event)->execute();
        $this->em->createQuery(\sprintf('UPDATE %s c SET c.reason = NULL, c.decisionMessage = NULL WHERE c.session IN (%s)', SessionCancellationRequest::class, $sessions))->setParameter('event', $event)->execute();
        $this->em->createQuery(\sprintf('UPDATE %s q SET q.instructions = NULL, q.decisionMessage = NULL WHERE q.session IN (%s)', VolunteerRequest::class, $sessions))->setParameter('event', $event)->execute();
        $this->em->createQuery(\sprintf('UPDATE %s p SET p.message = NULL, p.organizerMessage = NULL WHERE p.event = :event', Proposal::class))->setParameter('event', $event)->execute();

        $event->anonymizedAt = $now;

        return ['registrations' => $registrations, 'volunteers' => $volunteers];
    }
}
