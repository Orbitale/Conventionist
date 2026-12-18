<?php

declare(strict_types=1);

namespace App\Domain\Registration;

use App\Domain\Event\EventLifecycle;
use App\Domain\Schedule\Seats;
use App\Entity\Enum\SessionAccess;
use App\Entity\Enum\SessionStatus;
use App\Entity\Session;

/**
 * Quand peut-on s'inscrire (INS-01), modifier ou annuler son inscription (INS-07) ?
 */
final class RegistrationWindow
{
    /**
     * INS-01, SEC-25 : évènement et programme publiés, séance visible, sur inscription, ni annulée
     * ni commencée, inscriptions de l'évènement et de la séance ouvertes.
     */
    public static function isOpen(Session $session, \DateTimeImmutable $now): bool
    {
        $event = $session->event;

        return EventLifecycle::isSchedulePublic($event->status, $event->schedulePublished)
            && $session->visible
            && SessionStatus::Planned === $session->status
            && SessionAccess::Registration === $session->access
            && $session->registrationsOpen
            && !Seats::hasStarted($session->startsAt, $now)
            && EventLifecycle::isOpenFrom($event->registrationsOpen, $event->registrationsOpenAt, $event->endsAt, $now);
    }

    /**
     * INS-07 : son titulaire peut agir sur une inscription tant que l'évènement et le programme
     * sont publiés et que la séance n'a pas commencé. Une séance masquée ou fermée aux nouvelles
     * inscriptions reste modifiable par ses inscrits.
     */
    public static function isAvailable(Session $session): bool
    {
        return SessionStatus::Planned === $session->status && EventLifecycle::isSchedulePublic($session->event->status, $session->event->schedulePublished);
    }

    public static function isEditable(Session $session, \DateTimeImmutable $now): bool
    {
        return self::isAvailable($session) && !Seats::hasStarted($session->startsAt, $now);
    }
}
