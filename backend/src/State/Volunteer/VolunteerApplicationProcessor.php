<?php

declare(strict_types=1);

namespace App\State\Volunteer;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Account\Email\EmailCanonicalizer;
use App\Account\UserDirectory;
use App\ApiResource\Volunteer\ApplyAsVolunteerInput;
use App\ApiResource\Volunteer\VolunteerApplicationReceipt;
use App\Domain\Volunteer\ApplicationTransitions;
use App\Entity\Enum\DigestKind;
use App\Entity\Enum\VolunteerOrigin;
use App\Entity\Enum\VolunteerStatus;
use App\Entity\Event;
use App\Entity\User;
use App\Entity\Volunteer;
use App\Security\Demo\DemoMode;
use App\Security\Http\Violations;
use App\Security\RateLimit\RateLimitGuard;
use App\Security\Session\CurrentSession;
use App\State\Event\Api;
use App\State\Proposal\ManagerDigest;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Candidature publique (BEN-01 à BEN-03) : enregistrée tout de suite pour un compte connecté,
 * à confirmer par e-mail sinon. Sans session, la réponse est la même que l'adresse ait ou non une
 * candidature ou un compte (SEC-04, SEC-09).
 *
 * @implements ProcessorInterface<mixed, VolunteerApplicationReceipt>
 */
final readonly class VolunteerApplicationProcessor implements ProcessorInterface
{
    public function __construct(
        private EntityManagerInterface $em,
        private VolunteerSpaceProvider $space,
        private VolunteerApplications $applications,
        private StaffingLock $lock,
        private ManagerDigest $digest,
        private VolunteerNotifier $notifier,
        private UserDirectory $users,
        private RateLimitGuard $rateLimit,
        private CurrentSession $session,
        private ClockInterface $clock,
        private DemoMode $demo,
    ) {
    }

    public const string SUBMITTED = 'submitted';
    public const string CONFIRMATION_SENT = 'confirmation_sent';

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): VolunteerApplicationReceipt
    {
        \assert($data instanceof ApplyAsVolunteerInput);
        $event = $this->space->publicEvent($uriVariables['slug'] ?? null);
        $user = $this->session->user();
        $this->rateLimit->consume('public_form_ip', $this->rateLimit->clientKey());

        if (null !== $data->website && '' !== $data->website) {
            // Pot de miel (SEC-09) : réponse ordinaire, rien n'est enregistré.
            return new VolunteerApplicationReceipt(null === $user ? self::CONFIRMATION_SENT : self::SUBMITTED);
        }
        if (!$this->space->applicationsOpen($event)) {
            throw VolunteerLinkProcessor::closed();
        }

        return $user instanceof User ? $this->submit($event, $user, $data) : $this->submitAnonymously($event, $data);
    }

    private function submit(Event $event, User $user, ApplyAsVolunteerInput $input): VolunteerApplicationReceipt
    {
        $attached = false;
        $volunteer = Api::transaction($this->em, function () use ($event, $user, $input, &$attached): Volunteer {
            $this->lock->acquire($event);
            $active = $this->applications->activeFor($event, $user);
            if (null !== $active) {
                throw VolunteerApplications::alreadyApplied($active);
            }
            $sameAddress = $this->activeByAddress($event, $user->getEmail());
            if (null !== $sameAddress && VolunteerStatus::PendingConfirmation !== $sameAddress->status) {
                // Faite sans compte puis confirmée : c'est la même personne, elle la retrouve dans son
                // espace (CPT-08) au lieu d'en ouvrir une seconde.
                $this->applications->attach($sameAddress, $user);
                $attached = true;

                return $sameAddress;
            }
            if (null !== $sameAddress) {
                $this->em->remove($sameAddress);
                $this->em->flush();
            }
            $volunteer = $this->create($event, $user->getEmail(), $input, VolunteerStatus::Pending);
            $volunteer->user = $user;
            $this->digest->add($event, DigestKind::NewVolunteer, $volunteer->id);

            return $volunteer;
        });
        if ($attached) {
            throw VolunteerApplications::alreadyApplied($volunteer);
        }
        $this->notifier->application($volunteer, 'application_received');

        return new VolunteerApplicationReceipt(self::SUBMITTED, $volunteer->id);
    }

    /**
     * BEN-03 : une demande non confirmée est remplacée ; une candidature déjà en cours n'est pas
     * touchée, et son titulaire reçoit de quoi la retrouver.
     */
    private function submitAnonymously(Event $event, ApplyAsVolunteerInput $input): VolunteerApplicationReceipt
    {
        $email = null === $input->email ? Violations::fail(['email' => 'email.required']) : (EmailCanonicalizer::tryCanonicalize($input->email) ?? Violations::fail(['email' => 'email.invalid']));
        if (!$this->demo->acceptsAddress($email)) {
            Violations::fail(['email' => 'email.demo_domain']);
        }

        $existing = null;
        $volunteer = Api::transaction($this->em, function () use ($event, $email, $input, &$existing): ?Volunteer {
            $this->lock->acquire($event);
            // La charge est contrôlée avant de regarder l'existant : mêmes erreurs dans tous les cas.
            $this->validate($event, $input);
            $existing = $this->activeByAddress($event, $email);
            if (null !== $existing && VolunteerStatus::PendingConfirmation !== $existing->status) {
                return null;
            }
            if (null !== $existing) {
                $this->em->remove($existing);
                $this->em->flush();
            }
            $volunteer = $this->create($event, $email, $input, VolunteerStatus::PendingConfirmation);
            $volunteer->confirmBefore = $this->clock->now()->modify('+7 days');

            return $volunteer;
        });

        if (null === $volunteer) {
            \assert($existing instanceof Volunteer);
            $this->notifier->alreadyApplied($existing);

            return new VolunteerApplicationReceipt(self::CONFIRMATION_SENT);
        }

        return new VolunteerApplicationReceipt(self::CONFIRMATION_SENT, demoLink: $this->notifier->confirmation($volunteer)->demoLink);
    }

    private function create(Event $event, string $email, ApplyAsVolunteerInput $input, VolunteerStatus $status): Volunteer
    {
        $volunteer = new Volunteer($event, trim($input->name), $status, VolunteerOrigin::Public, $input->locale, $this->clock->now());
        $volunteer->emailCanonical = $email;
        $volunteer->message = VolunteerApplications::text($input->message);
        $this->em->persist($volunteer);
        $this->em->flush();
        $this->applications->update($volunteer, $input->name, $input->phone, $input->skills, $input->availabilities, $input->availabilityComment, $input->anywhere);
        foreach ($input->wishes as $index => $wish) {
            $this->applications->addWish($volunteer, $wish, \sprintf('wishes[%d].', $index));
        }

        return $volunteer;
    }

    private function validate(Event $event, ApplyAsVolunteerInput $input): void
    {
        VolunteerApplications::validateAvailabilities($input->availabilities);
        $shifts = [];
        foreach ($input->wishes as $index => $wish) {
            $path = \sprintf('wishes[%d].', $index);
            $shift = $this->applications->resolveWish($event, $wish, $path)[1];
            if (null !== $shift && isset($shifts[$shift->id->toRfc4122()])) {
                Violations::fail([$path.'shiftId' => 'wish.duplicate']);
            }
            if (null !== $shift) {
                $shifts[$shift->id->toRfc4122()] = true;
            }
        }
    }

    /**
     * Candidature publique en cours à cette adresse : saisie sans compte, ou faite par le compte qui
     * porte cette adresse. Une fiche créée à la main ne compte jamais (SEC-22).
     */
    private function activeByAddress(Event $event, string $email): ?Volunteer
    {
        $account = $this->users->findByEmail($email);

        return (null === $account ? null : $this->applications->activeFor($event, $account))
            ?? $this->em->getRepository(Volunteer::class)->findOneBy(['event' => $event, 'emailCanonical' => $email, 'origin' => VolunteerOrigin::Public, 'status' => ApplicationTransitions::ACTIVE]);
    }
}
