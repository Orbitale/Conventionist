<?php

declare(strict_types=1);

namespace App\Security\Voter;

use App\Domain\Event\EventLifecycle;
use App\Entity\Session;
use App\Entity\User;
use App\State\Event\EventAccess;

/**
 * Droits sur une séance (chaîne séance → évènement, SEC-02) :
 *
 *  - `SESSION_MANAGE` : gestionnaire de l'évènement ;
 *  - `SESSION_HOST` : animateur **validé** de la séance (copie figée `SessionHost`, PROP-14), ou
 *    gestionnaire ;
 *  - `SESSION_ATTENDEES_MANAGE` : gestionnaire ; animateur validé si le réglage « les animateurs
 *    gèrent les inscriptions » de l'évènement est actif (EVT-05, PROP-10).
 *
 * Un animateur n'agit que sur un évènement **publié** : sur un évènement dépublié ou archivé il ne
 * lui reste que sa proposition (SEC-25). Sur un évènement archivé, plus personne n'écrit (EVT-11) :
 * seules les requêtes de lecture passent.
 *
 * @extends ObjectVoter<Session>
 */
final class SessionVoter extends ObjectVoter
{
    public const string MANAGE = 'SESSION_MANAGE';
    public const string HOST = 'SESSION_HOST';
    public const string ATTENDEES_MANAGE = 'SESSION_ATTENDEES_MANAGE';

    public function __construct(private readonly EventAccess $access)
    {
    }

    protected function attributes(): array
    {
        return [self::MANAGE, self::HOST, self::ATTENDEES_MANAGE];
    }

    protected function subjectClass(): string
    {
        return Session::class;
    }

    protected function grants(string $attribute, object $subject, ?User $user): bool
    {
        $event = $subject->event;
        if (null === $user || !$this->access->allowsWrite($event)) {
            return false;
        }
        if ($this->access->isManager($event, $user)) {
            return true;
        }
        if (self::MANAGE === $attribute || !EventLifecycle::isPublic($event->status)) {
            return false;
        }
        if (self::ATTENDEES_MANAGE === $attribute && !$event->hostsManageRegistrations) {
            return false;
        }

        return $this->access->isValidatedHost($subject, $user);
    }

    protected function superAdminMayOverride(string $attribute, object $subject): bool
    {
        return $this->access->allowsWrite($subject->event);
    }
}
