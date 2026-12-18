<?php

declare(strict_types=1);

namespace App\State\Registration;

use App\Entity\Enum\RegistrationStatus;
use App\Entity\Enum\SignedLinkPurpose;
use App\Entity\Registration;
use App\Entity\SignedLink;
use App\Security\SignedLink\SignedLinks;
use App\State\Schedule\SessionChange;
use App\State\Schedule\SessionChangeListener;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Suites du déplacement ou de l'annulation d'une séance pour ses inscrits (PROG-08, PROG-09) :
 * liens de gestion révoqués ou prolongés jusqu'à la nouvelle fin, et e-mail si « Prévenir » est
 * coché (NOTIF-04). Une demande jamais confirmée ne reçoit rien (SEC-29).
 */
final readonly class RegistrationSessionListener implements SessionChangeListener
{
    public function __construct(private EntityManagerInterface $em, private SignedLinks $links, private RegistrationMailer $mailer)
    {
    }

    public function onSessionChange(SessionChange $change): void
    {
        $session = $change->session;
        // C3a a déjà passé les inscriptions actives à « annulée par l'organisation », en une requête.
        $criteria = $change->cancelled
            ? ['session' => $session, 'status' => RegistrationStatus::CancelledByOrganizer, 'cancelledAt' => $session->cancelledAt]
            : ['session' => $session, 'status' => [RegistrationStatus::Confirmed, RegistrationStatus::Pending]];
        $registrations = $this->em->getRepository(Registration::class)->findBy($criteria, ['createdAt' => 'ASC', 'id' => 'ASC']);
        foreach ($registrations as $registration) {
            if ($change->cancelled) {
                $this->em->refresh($registration);
                $this->links->revoke($registration, null, false);
                continue;
            }
            foreach ($this->em->getRepository(SignedLink::class)->findBy(['registration' => $registration, 'purpose' => SignedLinkPurpose::Manage, 'revokedAt' => null]) as $link) {
                $link->expiresAt = $session->endsAt;
            }
        }
        $this->em->flush();
        if (!$change->notify) {
            return;
        }
        foreach ($registrations as $registration) {
            if (null === $registration->confirmBefore) {
                $this->mailer->notify($registration, $change->cancelled ? 'session_cancelled' : 'session_moved', $change->reason);
            }
        }
    }
}
