<?php

declare(strict_types=1);

namespace App\Domain\Proposal;

use App\Entity\Enum\ProposalStatus;

/**
 * Machine à états d'une proposition (FS §4.7) :
 *
 *     envoyée → retenue → placée ; envoyée | retenue → refusée ; refusée → envoyée ;
 *     placée → retenue quand toutes ses séances sont annulées ; envoyée | retenue → retirée.
 */
final class ProposalTransitions
{
    /** Propositions « actives » d'un compte et par évènement (SECURITY annexe A). */
    public const int ACTIVE_PER_ACCOUNT_AND_EVENT = 5;
    public const int MAX_SUGGESTIONS = 10;

    /** États comptés dans le plafond des propositions actives. */
    public const array ACTIVE = [ProposalStatus::Submitted, ProposalStatus::Shortlisted, ProposalStatus::Placed];

    public static function canUpdate(ProposalStatus $status): bool
    {
        return ProposalStatus::Submitted === $status;
    }

    public static function canWithdraw(ProposalStatus $status): bool
    {
        return \in_array($status, [ProposalStatus::Submitted, ProposalStatus::Shortlisted], true);
    }

    public static function canShortlist(ProposalStatus $status): bool
    {
        return ProposalStatus::Submitted === $status;
    }

    public static function canDecline(ProposalStatus $status): bool
    {
        return \in_array($status, [ProposalStatus::Submitted, ProposalStatus::Shortlisted], true);
    }

    public static function canReopen(ProposalStatus $status): bool
    {
        return ProposalStatus::Declined === $status;
    }

    /**
     * Une activité retenue, ou déjà placée (activité répétée, PROP-07).
     */
    public static function canPlace(ProposalStatus $status): bool
    {
        return \in_array($status, [ProposalStatus::Shortlisted, ProposalStatus::Placed], true);
    }

    /**
     * État après l'annulation d'une séance de la proposition.
     */
    public static function afterCancellation(ProposalStatus $status, int $plannedSessions): ProposalStatus
    {
        return ProposalStatus::Placed === $status && 0 === $plannedSessions ? ProposalStatus::Shortlisted : $status;
    }
}
