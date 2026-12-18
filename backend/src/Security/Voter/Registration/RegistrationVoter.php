<?php

declare(strict_types=1);

namespace App\Security\Voter\Registration;

use App\Domain\Event\EventLifecycle;
use App\Entity\Registration;
use App\Entity\User;
use App\Security\Voter\ObjectVoter;
use App\State\Event\EventAccess;

/**
 * Droits sur une inscription (chaîne inscription → séance → évènement, SEC-02) :
 *
 *  - `REGISTRATION_OWN` : compte titulaire, quel que soit l'état de l'évènement (SEC-25) ; jamais
 *    le super-administrateur à sa place (Q-b01) ;
 *  - `REGISTRATION_MANAGE` : gestionnaire de l'évènement ;
 *  - `ATTENDEE_MANAGE` : gestionnaire ; animateur **validé** de la séance si l'évènement est publié
 *    et que ses animateurs gèrent les inscriptions (EVT-05, PROP-10, PROP-14).
 *
 * Sur un évènement archivé, plus aucune écriture de gestionnaire ou d'animateur (EVT-11).
 *
 * @extends ObjectVoter<Registration>
 */
final class RegistrationVoter extends ObjectVoter
{
    public const string OWN = 'REGISTRATION_OWN';
    public const string MANAGE = 'REGISTRATION_MANAGE';
    public const string ATTENDEE = 'ATTENDEE_MANAGE';

    public function __construct(private readonly EventAccess $access)
    {
    }

    protected function attributes(): array
    {
        return [self::OWN, self::MANAGE, self::ATTENDEE];
    }

    protected function subjectClass(): string
    {
        return Registration::class;
    }

    protected function grants(string $attribute, object $subject, ?User $user): bool
    {
        if (null === $user) {
            return false;
        }
        if (self::OWN === $attribute) {
            return null !== $subject->user && $subject->user->getId()->equals($user->getId());
        }
        $event = $subject->session->event;
        if (!$this->access->allowsWrite($event)) {
            return false;
        }

        return $this->access->isManager($event, $user)
            || (self::ATTENDEE === $attribute && EventLifecycle::isPublic($event->status) && $event->hostsManageRegistrations && $this->access->isValidatedHost($subject->session, $user));
    }

    protected function superAdminMayOverride(string $attribute, object $subject): bool
    {
        return self::OWN !== $attribute && $this->access->allowsWrite($subject->session->event);
    }
}
