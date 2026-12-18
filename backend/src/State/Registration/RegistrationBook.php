<?php

declare(strict_types=1);

namespace App\State\Registration;

use App\Account\UserDirectory;
use App\ApiResource\Registration\RegisterToSessionInput;
use App\Domain\Registration\PendingSeats;
use App\Domain\Registration\RegistrationWindow;
use App\Entity\Enum\RegistrationOrigin;
use App\Entity\Enum\RegistrationStatus;
use App\Entity\Enum\SignedLinkPurpose;
use App\Entity\Registration;
use App\Entity\Session;
use App\Entity\SignedLink;
use App\Entity\User;
use App\Security\Http\ApiProblemException;
use App\Security\SignedLink\SignedLinks;
use App\State\Activity\Locks;
use App\State\Event\Api;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Registre des inscriptions : toutes les écritures qui prennent ou rendent des places. Chaque
 * méthode s'exécute dans la transaction de l'appelant (`Api::transaction`), prend ses verrous puis
 * décide (SEC-14). Les e-mails partent après la validation.
 */
final readonly class RegistrationBook
{
    /** Durée du lien de confirmation : au-delà des 15 minutes, les places ne sont plus retenues. */
    public const string CONFIRM_LINK_LIFETIME = 'PT24H';

    public function __construct(
        private EntityManagerInterface $em,
        private RegistrationRules $rules,
        private RegistrationReader $registrations,
        private ClientLedger $ledger,
        private Locks $locks,
        private SignedLinks $links,
        private UserDirectory $users,
        private ClockInterface $clock,
    ) {
    }

    /**
     * INS-01 avec un compte : confirmée aussitôt.
     */
    public function register(Session $session, RegisterToSessionInput $input, User $user): Registration
    {
        $email = $user->getEmail();
        $this->rules->lock($session, $email);
        $this->assertOpen($session);
        $this->rules->assertPartySize($session, $input->partySize);
        $companions = $this->rules->companions($input->companions, $input->partySize);

        $existing = $this->registrations->ofPersonOnSession($session, $email);
        foreach ($existing as $registration) {
            if (RegistrationStatus::Confirmed === $registration->status) {
                throw ApiProblemException::conflict('already_registered', 'Vous êtes déjà inscrit à cette séance.', null === $registration->user ? [] : ['registrationId' => $registration->id->toRfc4122()]);
            }
        }
        if ($this->registrations->isBlocked($session->event, $email)) {
            throw ApiProblemException::conflict('registration_blocked', 'L\'organisation a bloqué vos inscriptions à cet évènement.');
        }
        // Une demande à confirmer sur la même adresse est remplacée : le compte la prouve.
        $this->discard($existing);
        if (!$this->rules->personMayHold($session, $email, $input->partySize)) {
            throw $this->rules->personLimit($session);
        }
        $this->rules->assertSeats($session, $input->partySize);

        $registration = $this->create($session, Api::name($input->name), $input->partySize, RegistrationStatus::Confirmed, RegistrationOrigin::Public, $user->getLocale());
        $registration->user = $user;
        $this->rules->replaceCompanions($registration, $companions);
        $this->em->flush();

        return $registration;
    }

    /**
     * INS-03 sans compte. Les refus **visibles** (complet, plafonds de demandes) sont décidés comme
     * si l'adresse était inconnue ; tout ce qui dépend de l'adresse (déjà inscrite, bloquée, plafond
     * atteint) ne change que l'e-mail envoyé, jamais la réponse (INS-04, SEC-04).
     */
    public function request(Session $session, RegisterToSessionInput $input, string $email): RegistrationRequest
    {
        $this->rules->lock($session, $email, $this->ledger->key($session->event));
        $this->assertOpen($session);
        if ($session->event->accountRequiredForRegistration) {
            throw ApiProblemException::forbidden('account_required', 'Un compte est exigé pour s\'inscrire à cet évènement.');
        }
        $this->rules->assertPartySize($session, $input->partySize);
        $companions = $this->rules->companions($input->companions, $input->partySize);
        $name = Api::name($input->name);
        if ($input->partySize > RegistrationReader::maxSeats($session->event)) {
            throw $this->rules->personLimit($session);
        }

        // Le plafond de ce client d'abord : une seconde demande sur la séance ne renseigne pas sur les
        // places que la première a retenues ou non.
        if (!$this->ledger->allows($session, $email)) {
            throw self::pendingLimit();
        }
        $own = $this->ledger->own($session, $email);
        $this->rules->assertSeats($session, $input->partySize, $own);
        $pendingSeats = $this->registrations->pendingSeats($session) - ($own->partySize ?? 0);
        if (!PendingSeats::allows($session->capacity, $pendingSeats, $input->partySize)) {
            throw self::pendingLimit();
        }

        // À partir d'ici, la réponse est toujours la même.
        $existing = $this->registrations->ofPersonOnSession($session, $email);
        $confirmed = array_find($existing, static fn (Registration $r): bool => RegistrationStatus::Confirmed === $r->status);
        $blocked = $this->registrations->isBlocked($session->event, $email);
        if ($blocked || null !== $confirmed) {
            $this->ledger->record($session, $email, null);

            return $blocked ? new RegistrationRequest() : new RegistrationRequest(existing: $confirmed);
        }
        $this->discard($existing);
        if (!$this->rules->personMayHold($session, $email, $input->partySize)) {
            $this->ledger->record($session, $email, null);

            return new RegistrationRequest(limitReached: true);
        }

        $now = $this->clock->now();
        $registration = $this->create($session, $name, $input->partySize, RegistrationStatus::Pending, RegistrationOrigin::Public, $input->locale);
        $registration->emailCanonical = $email;
        $registration->confirmBefore = $now->add(new \DateInterval(PendingSeats::LIFETIME));
        $this->rules->replaceCompanions($registration, $companions);
        $token = $this->links->issue($registration, SignedLinkPurpose::Confirm, min($now->add(new \DateInterval(self::CONFIRM_LINK_LIFETIME)), $session->startsAt));
        $this->ledger->record($session, $email, $registration);

        return new RegistrationRequest($registration, $token);
    }

    /**
     * INS-03 : le titulaire de l'adresse confirme. Passé 15 minutes, l'inscription est retentée sous
     * verrou et échoue proprement si la séance est pleine. L'adresse étant prouvée, l'inscription
     * rejoint le compte vérifié de même adresse (CPT-08).
     *
     * @return string|null jeton de gestion à envoyer ; nul si l'inscription a rejoint un compte
     */
    public function confirm(SignedLink $link, Registration $registration): ?string
    {
        $session = $registration->session;
        $email = $registration->emailCanonical ?? throw $this->invalidLink();
        $this->rules->lock($session, $email);
        $this->em->refresh($link);
        if (!$this->links->isUsable($link)) {
            throw $this->invalidLink();
        }
        $this->em->refresh($registration);
        $this->assertOpen($session);
        if (RegistrationStatus::Pending !== $registration->status) {
            throw ApiProblemException::conflict('invalid_state', 'Cette inscription n\'est plus à confirmer.');
        }
        if (array_any($this->registrations->ofPersonOnSession($session, $email), static fn (Registration $r): bool => $r !== $registration)) {
            throw ApiProblemException::conflict('already_registered', 'Cette adresse a déjà une inscription à cette séance.');
        }
        if ($this->registrations->isBlocked($session->event, $email)) {
            throw ApiProblemException::conflict('registration_blocked', 'L\'organisation a bloqué les inscriptions de cette adresse.');
        }
        if (!$this->rules->personMayHold($session, $email, $registration->partySize, $registration)) {
            throw $this->rules->personLimit($session);
        }
        $this->rules->assertSeats($session, $registration->partySize, $registration);

        $registration->status = RegistrationStatus::Confirmed;
        $registration->confirmBefore = null;
        $this->links->consume($link);
        $owner = $this->users->findByEmail($email);
        if (null !== $owner && $owner->isActive()) {
            $this->attach($registration, $owner);

            return null;
        }

        return $this->links->issue($registration, SignedLinkPurpose::Manage, $session->endsAt);
    }

    /**
     * INS-07. Les places supplémentaires seulement sont soumises à la jauge et aux plafonds : une
     * inscription forcée par un gestionnaire, ou devenue trop grande, reste modifiable.
     *
     * @param array<mixed> $companions
     */
    public function update(Registration $registration, string $name, int $partySize, array $companions, ?int $version = null): void
    {
        $session = $registration->session;
        $email = $this->registrations->email($registration);
        $this->rules->lock($session, $email);
        $this->em->refresh($registration);
        if (null !== $version) {
            Api::checkVersion($registration->version, $version);
        }
        $this->rules->assertEditable($registration);
        $this->rules->assertPartySize($session, $partySize, $registration->partySize);
        $names = $this->rules->companions($companions, $partySize);
        $name = Api::name($name);
        if ($partySize > $registration->partySize) {
            if (null !== $email && !$this->rules->personMayHold($session, $email, $partySize, $registration)) {
                throw $this->rules->personLimit($session);
            }
            $this->rules->assertSeats($session, $partySize, $registration);
        }
        $before = $registration->version;
        $registration->name = $name;
        $registration->partySize = $partySize;
        $this->rules->replaceCompanions($registration, $names);
        $this->locks->touch($registration, $before);
    }

    /**
     * INS-07 : annulation par le titulaire. Ses liens sont révoqués (SEC-17).
     */
    public function cancelOwn(Registration $registration, ?int $version = null): void
    {
        $this->rules->lock($registration->session, $this->registrations->email($registration));
        $this->em->refresh($registration);
        if (null !== $version) {
            Api::checkVersion($registration->version, $version);
        }
        $this->rules->assertEditable($registration);
        $this->markCancelled($registration, RegistrationStatus::Cancelled, null);
    }

    /**
     * INS-08, PROP-10 : annulation par l'organisation ou un animateur. L'état d'une demande non
     * confirmée avant l'annulation est renvoyé : elle ne donne lieu à aucun e-mail.
     *
     * @return bool vrai si l'inscrit est à prévenir
     */
    public function cancelByOrganizer(Registration $registration, ?string $reason): bool
    {
        $this->rules->lock($registration->session, $this->registrations->email($registration));
        $this->em->refresh($registration);
        if (!$this->registrations->isActive($registration)) {
            throw ApiProblemException::conflict('invalid_state', 'Cette inscription est déjà annulée.', ['status' => $registration->status->value]);
        }
        $notify = RegistrationStatus::Confirmed === $registration->status;
        $this->markCancelled($registration, RegistrationStatus::CancelledByOrganizer, $reason);

        return $notify;
    }

    public function markCancelled(Registration $registration, RegistrationStatus $status, ?string $reason): void
    {
        $registration->status = $status;
        $registration->cancellationReason = $reason;
        $registration->cancelledAt = $this->clock->now();
        $this->links->revoke($registration, null, false);
    }

    /**
     * INS-08, PROP-10 : ajout à la main. Ne rattache rien et n'occupe pas l'unicité (SEC-22).
     */
    public function addManually(Session $session, string $name, int $partySize, RegistrationOrigin $origin, string $locale, ?string $contact = null, bool $overrideCapacity = false): Registration
    {
        $this->rules->lock($session);
        $this->rules->assertAcceptsManual($session);
        if (!$overrideCapacity) {
            $this->rules->assertSeats($session, $partySize);
        }
        $registration = $this->create($session, Api::name($name), $partySize, RegistrationStatus::Confirmed, $origin, $locale);
        $registration->manualContact = $contact;
        $this->em->flush();

        return $registration;
    }

    public function checkIn(Registration $registration, bool $present): void
    {
        $this->rules->lock($registration->session, $this->registrations->email($registration));
        $this->em->refresh($registration);
        if (RegistrationStatus::Confirmed !== $registration->status) {
            throw ApiProblemException::conflict('invalid_state', 'Seule une inscription confirmée se pointe.', ['status' => $registration->status->value]);
        }
        $registration->checkedInAt = $present ? $registration->checkedInAt ?? $this->clock->now() : null;
    }

    /**
     * Rattache une inscription **confirmée** au compte vérifié de même adresse (CPT-08, SEC-22). Les
     * liens sont révoqués : le compte la gère désormais.
     */
    public function attach(Registration $registration, User $user): void
    {
        $registration->user = $user;
        $registration->emailCanonical = null;
        $this->links->revoke($registration, null, false);
        $this->em->flush();
    }

    private function create(Session $session, string $name, int $partySize, RegistrationStatus $status, RegistrationOrigin $origin, string $locale): Registration
    {
        $registration = new Registration($session, $name, $partySize, $status, $origin, $locale, $this->clock->now());
        $this->em->persist($registration);

        return $registration;
    }

    /**
     * Demandes non confirmées remplacées ou échues : personne n'a prouvé l'adresse, rien à garder.
     *
     * @param list<Registration> $registrations
     */
    private function discard(array $registrations): void
    {
        foreach ($registrations as $registration) {
            $this->em->remove($registration);
        }
        $this->em->flush();
    }

    /**
     * Revérifié sous verrou : la séance a pu fermer, commencer ou être annulée depuis la lecture.
     */
    private function assertOpen(Session $session): void
    {
        if (!RegistrationWindow::isOpen($session, $this->clock->now())) {
            throw Api::notFound();
        }
    }

    private static function pendingLimit(): ApiProblemException
    {
        return ApiProblemException::conflict('pending_limit', 'Trop de demandes en attente de confirmation : réessayez dans quelques minutes.');
    }

    private function invalidLink(): ApiProblemException
    {
        return ApiProblemException::badRequest('invalid_token', 'Lien invalide, expiré ou déjà utilisé.');
    }
}
