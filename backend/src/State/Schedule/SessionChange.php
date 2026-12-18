<?php

declare(strict_types=1);

namespace App\State\Schedule;

use App\Entity\Location;
use App\Entity\Session;
use App\Entity\VolunteerShift;

/**
 * Ce qui vient d'arriver à une séance : déplacement (nouvel horaire ou nouvel emplacement déjà
 * portés par la séance, anciens ici) ou annulation.
 */
final readonly class SessionChange
{
    /**
     * @param bool                 $notify         case « Prévenir les personnes concernées » (NOTIF-04)
     * @param list<VolunteerShift> $shiftedShifts  créneaux bénévoles liés dont l'horaire a changé
     * @param list<VolunteerShift> $unlinkedShifts créneaux bénévoles dont le lien a été retiré
     */
    public function __construct(
        public Session $session,
        public bool $cancelled,
        public \DateTimeImmutable $previousStartsAt,
        public \DateTimeImmutable $previousEndsAt,
        public Location $previousLocation,
        public bool $notify,
        public ?string $reason = null,
        public array $shiftedShifts = [],
        public array $unlinkedShifts = [],
    ) {
    }
}
