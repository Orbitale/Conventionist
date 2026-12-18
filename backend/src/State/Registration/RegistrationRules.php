<?php

declare(strict_types=1);

namespace App\State\Registration;

use App\Domain\Registration\Companions;
use App\Domain\Registration\PersonLimit;
use App\Domain\Registration\RegistrationWindow;
use App\Domain\Schedule\Seats;
use App\Entity\Enum\RegistrationStatus;
use App\Entity\Enum\SessionAccess;
use App\Entity\Enum\SessionStatus;
use App\Entity\Registration;
use App\Entity\RegistrationCompanion;
use App\Entity\Session;
use App\Security\Http\ApiProblemException;
use App\Security\Http\Violations;
use App\State\Activity\Locks;
use App\State\Schedule\ScheduleReader;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Règles de la jauge et des plafonds par personne (INS-02, INS-07, INS-11), évaluées **sous
 * verrou** (SEC-14) : `lock()` d'abord, puis les contrôles, puis l'écriture, dans la même
 * transaction. Seul point du code qui décide qu'une inscription tient dans une séance.
 */
final readonly class RegistrationRules
{
    public function __construct(
        private EntityManagerInterface $em,
        private Locks $locks,
        private RegistrationReader $registrations,
        private ScheduleReader $schedule,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Évènement (partagé) → personne → séance. Relit la séance et ses réglages.
     *
     * @param string|null $email     personne concernée ; nulle pour un ajout manuel
     * @param string|null $clientKey registre de l'adresse cliente, pour une demande sans compte
     */
    public function lock(Session $session, ?string $email = null, ?string $clientKey = null): void
    {
        $this->locks->sharedEvent($session->event);
        if (null !== $clientKey) {
            $this->locks->key($clientKey);
        }
        if (null !== $email) {
            $this->lockPerson($session, $email);
        }
        $this->locks->session($session);
    }

    public function lockPerson(Session $session, string $email): void
    {
        $this->locks->key('registrant:'.$session->event->id->toRfc4122().':'.$email);
    }

    /**
     * Taille de groupe : 422, la limite est publique.
     */
    public function assertPartySize(Session $session, int $partySize, int $current = 0): void
    {
        if ($partySize > $current && $partySize > Seats::groupSize($session->maxGroupSize, $session->capacity)) {
            Violations::fail(['partySize' => 'party_size.too_large']);
        }
    }

    /**
     * @param array<mixed> $names
     *
     * @return list<string>
     */
    public function companions(array $names, int $partySize): array
    {
        $clean = Companions::clean($names);
        $error = Companions::error($clean, $partySize);
        if (null !== $error) {
            Violations::fail(['companions' => $error]);
        }

        return $clean;
    }

    /**
     * INS-02 : l'effectif tient-il dans les places restantes ? 409 `session_full` sinon. `seatsLeft`
     * ne dit que ce que la jauge publique et le refus disent déjà : au plus tant de places. Le nombre
     * exact révélerait les demandes à confirmer, donc si une adresse était déjà inscrite (INS-04).
     *
     * @param Registration|null $replaced inscription dont les places seront rendues
     */
    public function assertSeats(Session $session, int $partySize, ?Registration $replaced = null): void
    {
        $taken = $this->schedule->seatsTakenOf($session) - $this->seatsOf($session, $replaced);
        if (null !== $session->capacity && $taken + $partySize > $session->capacity) {
            $confirmed = $this->schedule->confirmedSeatsOf($session) - (RegistrationStatus::Confirmed === $replaced?->status ? $this->seatsOf($session, $replaced) : 0);

            throw ApiProblemException::conflict('session_full', 'Il ne reste pas assez de places.', ['seatsLeft' => min($partySize - 1, max(0, $session->capacity - $confirmed))]);
        }
    }

    /**
     * INS-11 : la personne peut-elle détenir ces places en plus des siennes ?
     */
    public function personMayHold(Session $session, string $email, int $partySize, ?Registration $except = null): bool
    {
        $held = $this->registrations->activeOfPerson($session->event, $email, $except);
        $peak = PersonLimit::peak($session->startsAt, $session->endsAt, array_map(static fn (Registration $r): array => [$r->session->startsAt, $r->session->endsAt, $r->partySize], $held));

        return PersonLimit::canRegister(\count($held)) && $peak + $partySize <= RegistrationReader::maxSeats($session->event);
    }

    public function personLimit(Session $session): ApiProblemException
    {
        return ApiProblemException::conflict('person_limit', 'Trop de places ou d\'inscriptions pour une même personne.', ['maxConcurrentSeats' => RegistrationReader::maxSeats($session->event), 'maxRegistrations' => PersonLimit::ACTIVE_PER_EVENT]);
    }

    /**
     * INS-07 : le titulaire peut-il encore modifier ou annuler ?
     */
    public function assertEditable(Registration $registration): void
    {
        $session = $registration->session;
        if (!$this->registrations->isActive($registration) || !RegistrationWindow::isAvailable($session)) {
            throw ApiProblemException::conflict('invalid_state', 'Cette inscription ne peut plus être modifiée.', ['status' => $registration->status->value]);
        }
        if (Seats::hasStarted($session->startsAt, $this->clock->now())) {
            throw ApiProblemException::conflict('session_started', 'La séance a commencé.');
        }
    }

    /**
     * Ajout par un gestionnaire ou un animateur : séance sur inscription et non annulée. Possible
     * séance commencée (accueil sur place) et inscriptions du public fermées.
     */
    public function assertAcceptsManual(Session $session): void
    {
        if (SessionStatus::Planned !== $session->status || SessionAccess::Registration !== $session->access) {
            throw ApiProblemException::conflict('invalid_state', 'Cette séance ne reçoit pas d\'inscriptions.');
        }
    }

    /**
     * @param list<string> $names
     */
    public function replaceCompanions(Registration $registration, array $names): void
    {
        foreach ($this->em->getRepository(RegistrationCompanion::class)->findBy(['registration' => $registration]) as $companion) {
            $this->em->remove($companion);
        }
        foreach ($names as $position => $name) {
            $companion = new RegistrationCompanion($registration, $name);
            $companion->position = $position;
            $this->em->persist($companion);
        }
    }

    private function seatsOf(Session $session, ?Registration $registration): int
    {
        return null !== $registration && $registration->session->id->equals($session->id) && $this->registrations->isActive($registration) ? $registration->partySize : 0;
    }
}
