<?php

declare(strict_types=1);

namespace App\State\Schedule;

use App\ApiResource\Schedule\LinkedShiftDecisionInput;
use App\Entity\Session;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Suit un déplacement ou une annulation de séance du début à la fin : état d'avant, créneaux
 * bénévoles liés, puis diffusion aux domaines intéressés (`SessionChangeListener`).
 */
final readonly class SessionChanges
{
    /**
     * @param iterable<SessionChangeListener> $listeners
     */
    public function __construct(
        private LinkedShifts $linkedShifts,
        #[AutowireIterator('app.session_change_listener')]
        private iterable $listeners,
    ) {
    }

    /**
     * À appeler **avant** de modifier la séance : retient son horaire et son emplacement.
     */
    public function begin(Session $session, bool $notify, ?string $reason, bool $cancelled = false): SessionChange
    {
        return new SessionChange($session, $cancelled, $session->startsAt, $session->endsAt, $session->location, $notify, $reason);
    }

    /**
     * Applique les décisions sur les créneaux bénévoles liés (PROG-08).
     *
     * @param array<mixed> $decisions
     */
    public function withShifts(SessionChange $change, array $decisions, int $delta): SessionChange
    {
        $typed = [];
        foreach ($decisions as $decision) {
            if ($decision instanceof LinkedShiftDecisionInput) {
                $typed[] = $decision;
            }
        }
        $shifted = $this->linkedShifts->apply($change->session, $typed, $delta);

        return new SessionChange($change->session, $change->cancelled, $change->previousStartsAt, $change->previousEndsAt, $change->previousLocation, $change->notify, $change->reason, $shifted, $change->unlinkedShifts);
    }

    /**
     * BENO-R2 : à l'annulation, les liens disparaissent sans supprimer les créneaux.
     */
    public function withoutLinks(SessionChange $change): SessionChange
    {
        return new SessionChange($change->session, $change->cancelled, $change->previousStartsAt, $change->previousEndsAt, $change->previousLocation, $change->notify, $change->reason, $change->shiftedShifts, $this->linkedShifts->unlinkAll($change->session));
    }

    /**
     * À appeler une fois la séance modifiée et écrite, dans la même transaction.
     */
    public function publish(SessionChange $change): void
    {
        foreach ($this->listeners as $listener) {
            $listener->onSessionChange($change);
        }
    }
}
