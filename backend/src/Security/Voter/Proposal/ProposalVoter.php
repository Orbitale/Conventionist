<?php

declare(strict_types=1);

namespace App\Security\Voter\Proposal;

use App\Entity\Proposal;
use App\Entity\User;
use App\Security\Voter\ObjectVoter;
use App\State\Activity\ActivityReader;
use App\State\Event\EventAccess;

/**
 * Droits sur une proposition (PROP-05 à PROP-07) :
 *
 *  - `PROPOSAL_OWN` : animateur de l'activité proposée, quel que soit l'état de l'évènement
 *    (SEC-25) ; jamais le super-administrateur à sa place (Q-b01) ;
 *  - `PROPOSAL_DECIDE` : gestionnaire de l'évènement ; lecture seule une fois archivé (EVT-11).
 *
 * @extends ObjectVoter<Proposal>
 */
final class ProposalVoter extends ObjectVoter
{
    public const string OWN = 'PROPOSAL_OWN';
    public const string DECIDE = 'PROPOSAL_DECIDE';

    public function __construct(private readonly EventAccess $access, private readonly ActivityReader $activities)
    {
    }

    protected function attributes(): array
    {
        return [self::OWN, self::DECIDE];
    }

    protected function subjectClass(): string
    {
        return Proposal::class;
    }

    protected function grants(string $attribute, object $subject, ?User $user): bool
    {
        if (null === $user) {
            return false;
        }

        return self::OWN === $attribute
            ? $this->activities->isHost($subject->activity, $user)
            : $this->access->allowsWrite($subject->event) && $this->access->isManager($subject->event, $user);
    }

    protected function superAdminMayOverride(string $attribute, object $subject): bool
    {
        return self::DECIDE === $attribute && $this->access->allowsWrite($subject->event);
    }
}
