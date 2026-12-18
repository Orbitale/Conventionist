<?php

declare(strict_types=1);

namespace App\Security\Voter;

use App\Domain\Event\EventLifecycle;
use App\Entity\Event;
use App\Entity\User;
use App\State\Event\EventAccess;

/**
 * Droits sur un évènement (chantier C3a, docs/API-CONTRACT.md §2.2) :
 *
 *  - `EVENT_READ` : gestionnaire de l'évènement (GE), y compris archivé ;
 *  - `EVENT_MANAGE` : GE, **refusé sur un évènement archivé** (lecture seule, EVT-11), pour tous,
 *    super-administrateur compris — il se désarchive par `unarchiveEvent` (`EVENT_READ`) ;
 *  - `EVENT_ANONYMIZE` : GE (la condition « évènement terminé » est un 409 du processor) ;
 *  - `EVENT_ACCESS` : compte ayant un lien avec l'évènement, quel que soit son état (SEC-25).
 *
 * Le super-administrateur avec second facteur passe d'office (classe de base, ROL-06).
 *
 * @extends ObjectVoter<Event>
 */
final class EventVoter extends ObjectVoter
{
    public const string READ = 'EVENT_READ';
    public const string MANAGE = 'EVENT_MANAGE';
    public const string ANONYMIZE = 'EVENT_ANONYMIZE';
    public const string ACCESS = 'EVENT_ACCESS';

    public function __construct(private readonly EventAccess $access)
    {
    }

    protected function attributes(): array
    {
        return [self::READ, self::MANAGE, self::ANONYMIZE, self::ACCESS];
    }

    protected function subjectClass(): string
    {
        return Event::class;
    }

    protected function grants(string $attribute, object $subject, ?User $user): bool
    {
        if (null === $user) {
            return false;
        }

        return match ($attribute) {
            self::MANAGE => !EventLifecycle::isReadOnly($subject->status) && $this->access->isManager($subject, $user),
            self::ACCESS => [] !== $this->access->roles($subject, $user),
            default => $this->access->isManager($subject, $user),
        };
    }

    protected function superAdminMayOverride(string $attribute, object $subject): bool
    {
        return self::MANAGE !== $attribute || !EventLifecycle::isReadOnly($subject->status);
    }
}
