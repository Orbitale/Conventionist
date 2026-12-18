<?php

declare(strict_types=1);

namespace App\State\Registration;

use App\Account\Event\AccountEmailVerified;
use App\Entity\Enum\RegistrationStatus;
use App\Entity\Registration;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * CPT-08, SEC-22 : à la vérification d'une adresse (création de compte ou changement d'e-mail),
 * les inscriptions **confirmées par lien** à cette adresse rejoignent le compte. Une demande non
 * confirmée ou un ajout manuel portant la même adresse ne sont jamais rattachés.
 */
#[AsEventListener]
final readonly class AttachRegistrationsOnVerifiedEmail
{
    public function __construct(private EntityManagerInterface $em, private RegistrationReader $registrations, private RegistrationBook $book)
    {
    }

    public function __invoke(AccountEmailVerified $event): void
    {
        $email = $event->user->getEmail();
        foreach ($this->em->getRepository(Registration::class)->findBy(['emailCanonical' => $email, 'user' => null, 'status' => RegistrationStatus::Confirmed]) as $registration) {
            // Le compte a déjà sa propre inscription à cette séance : celle-ci garde son lien (INS-04).
            if (array_any($this->registrations->ofPersonOnSession($registration->session, $email), static fn (Registration $r): bool => $r->user === $event->user)) {
                continue;
            }
            $this->book->attach($registration, $event->user);
        }
    }
}
