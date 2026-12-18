<?php

declare(strict_types=1);

namespace App\DataFixtures;

use App\Entity\Enum\RegistrationOrigin;
use App\Entity\Enum\RegistrationStatus;
use App\Entity\Registration;
use App\Entity\RegistrationCompanion;
use App\Entity\Session;
use App\Entity\User;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Common\DataFixtures\DependentFixtureInterface;
use Doctrine\Persistence\ObjectManager;

/**
 * Inscriptions de l'évènement principal : groupe avec compte, personnes sans compte, ajout sur
 * place, annulation, et une séance presque complète.
 */
final class RegistrationFixtures extends Fixture implements DependentFixtureInterface
{
    /** [séance, compte, adresse, nom, effectif, accompagnants, état, origine] */
    private const array REGISTRATIONS = [
        ['esteren-1', 'PA', null, 'Paola Participante', 3, ['Camille', 'Dominique'], RegistrationStatus::Confirmed, RegistrationOrigin::Public],
        ['esteren-1', null, 'sacha@demo.invalid', 'Sacha Petit', 2, ['Noa'], RegistrationStatus::Confirmed, RegistrationOrigin::Public],
        ['painting-1', 'BE', null, 'Bastien Bénévole', 1, [], RegistrationStatus::Confirmed, RegistrationOrigin::Public],
        ['painting-1', null, null, 'Famille Leroy', 4, [], RegistrationStatus::Confirmed, RegistrationOrigin::Manager],
        ['round-table', 'PA', null, 'Paola Participante', 1, [], RegistrationStatus::Confirmed, RegistrationOrigin::Public],
        ['round-table', null, 'alex@demo.invalid', 'Alex Moreau', 2, [], RegistrationStatus::Cancelled, RegistrationOrigin::Public],
        ['night-game', 'BE', null, 'Bastien Bénévole', 2, ['Charlie'], RegistrationStatus::Confirmed, RegistrationOrigin::Public],
        ['concert', 'PA', null, 'Paola Participante', 2, ['Camille'], RegistrationStatus::Confirmed, RegistrationOrigin::Public],
        ['painting-cancelled', 'PA', null, 'Paola Participante', 1, [], RegistrationStatus::CancelledByOrganizer, RegistrationOrigin::Public],
    ];

    public function __construct(private readonly ReferenceDate $referenceDate)
    {
    }

    public function getDependencies(): array
    {
        return [ScheduleFixtures::class];
    }

    public function load(ObjectManager $manager): void
    {
        foreach (self::REGISTRATIONS as $index => [$session, $account, $email, $name, $size, $companions, $status, $origin]) {
            $createdAt = $this->referenceDate->at('-'.(12 - $index).' days 19:15', EventFixtures::TIMEZONE);
            $registration = new Registration($this->getReference(ScheduleFixtures::session($session), Session::class), $name, $size, $status, $origin, 'fr', $createdAt);
            $registration->user = null === $account ? null : $this->getReference(AccountFixtures::ref($account), User::class);
            $registration->emailCanonical = $email;
            if (RegistrationStatus::Confirmed !== $status) {
                $registration->cancelledAt = $this->referenceDate->at('-2 days 11:00', EventFixtures::TIMEZONE);
            }
            if (RegistrationStatus::CancelledByOrganizer === $status) {
                $registration->cancellationReason = $registration->session->cancellationReason;
            }
            $manager->persist($registration);
            foreach ($companions as $position => $companion) {
                $line = new RegistrationCompanion($registration, $companion);
                $line->position = $position;
                $manager->persist($line);
            }
        }
        $manager->flush();
    }
}
