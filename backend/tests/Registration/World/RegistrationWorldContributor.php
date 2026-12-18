<?php

declare(strict_types=1);

namespace App\Tests\Registration\World;

use App\Entity\Enum\RegistrationOrigin;
use App\Entity\Enum\RegistrationStatus;
use App\Entity\Enum\SignedLinkPurpose;
use App\Entity\Registration;
use App\Entity\RegistrationBlock;
use App\Entity\RegistrationCompanion;
use App\Entity\Session;
use App\Security\SignedLink\SignedLinks;
use App\Security\Token\OpaqueToken;
use App\Tests\Activity\World\HostedWorld;
use App\Tests\Security\Matrix\Actor;
use App\Tests\Security\Tooling\Services;
use App\Tests\Security\World\MatrixWorld;
use App\Tests\Security\World\WorldContributor;

/**
 * Monde de référence C3b, inscriptions (noms de `matrix-drafts/WORLD-NEEDS-b.md`). `sessionA`, jauge
 * 12 : 6 places prises — `registrationA` 2, `registrationLinkA` 2, `registrationPendingA` 1 (des 2
 * places « à confirmer » permises), `registrationManualA` 1.
 *
 * | Nom | Contenu |
 * |---|---|
 * | `registrationA` (complétée) | PA_OWNER, un accompagnant |
 * | `registrationCancelledByOrgA` | PA_OWNER, `sessionOtherA`, annulée par l'organisation avec motif |
 * | `registrationCancelledByOrgOtherA` | la même pour PA_OTHER, `sessionOrganizationA` |
 * | `registrationLinkA` | `link-valid@matrix.test`, confirmée ; jetons `registrationManageToken`, `registrationExpiredToken`, `registrationRevokedToken` |
 * | `registrationPendingA` | `pending@matrix.test` ; jeton `registrationConfirmToken` |
 * | `registrationUnconfirmedA` | `late@matrix.test`, échue ; jeton `registrationConfirmExpiredToken` |
 * | `registrationManualA` | ajout manuel avec contact |
 * | `registrationBlockA`, `registrationBlockUserA` | `bloque@matrix.test` ; compte hors acteurs `userBlockedA` |
 * | `registrationB`, `registrationLinkB` (`registrationManageTokenB`), `registrationBlockB` | symétriques, `sessionHostedB` |
 */
final class RegistrationWorldContributor implements WorldContributor
{
    private const array RESOURCES = ['registration', 'registration-public', 'attendee', 'registration-manager'];

    public function order(): int
    {
        return 32;
    }

    public function build(MatrixWorld $world): void
    {
        $em = $world->em();
        $now = $world->now();
        $links = Services::get($world->container, SignedLinks::class);
        $em->persist(new RegistrationCompanion(HostedWorld::object($world, 'registrationA', Registration::class), 'Camille'));

        foreach (['registrationCancelledByOrgA' => ['sessionOtherA', Actor::PA_OWNER], 'registrationCancelledByOrgOtherA' => ['sessionOrganizationA', Actor::PA_OTHER]] as $name => [$session, $actor]) {
            $cancelled = $this->registration($world, $name, $session, $world->user($actor)->getDisplayName(), 1, RegistrationStatus::CancelledByOrganizer);
            $cancelled->user = $world->user($actor);
            $cancelled->cancellationReason = 'Table supprimée';
            $cancelled->cancelledAt = $now;
        }

        $link = $this->registration($world, 'registrationLinkA', 'sessionA', 'Porteuse du lien', 2);
        $link->emailCanonical = 'link-valid@matrix.test';
        $em->persist(new RegistrationCompanion($link, 'Dominique'));

        $pending = $this->registration($world, 'registrationPendingA', 'sessionA', 'À confirmer', 1, RegistrationStatus::Pending);
        $pending->emailCanonical = 'pending@matrix.test';
        $pending->confirmBefore = $now->modify('+15 minutes');

        $late = $this->registration($world, 'registrationUnconfirmedA', 'sessionA', 'Jamais confirmée', 1, RegistrationStatus::Pending);
        $late->emailCanonical = 'late@matrix.test';
        $late->confirmBefore = $now->modify('-1 day');

        $manual = $this->registration($world, 'registrationManualA', 'sessionA', 'Ajout manuel A', 1, origin: RegistrationOrigin::Manager);
        $manual->manualContact = '+33 6 00 00 00 00';

        $block = new RegistrationBlock(HostedWorld::event($world, 'eventA'), $now);
        $block->emailCanonical = 'bloque@matrix.test';
        $em->persist($block);
        $world->set('registrationBlockA', $block);
        $blockUser = new RegistrationBlock(HostedWorld::event($world, 'eventA'), $now);
        $blockUser->user = HostedWorld::account($world, 'userBlockedA', 'blocked-a@matrix.test', 'Compte bloqué A');
        $em->persist($blockUser);
        $world->set('registrationBlockUserA', $blockUser);

        // ---- Association B ----
        $b = $this->registration($world, 'registrationB', 'sessionHostedB', 'Participante B', 2);
        $b->user = HostedWorld::account($world, 'userRegistrantB', 'registrant-b@matrix.test', 'Participante B');
        $linkB = $this->registration($world, 'registrationLinkB', 'sessionHostedB', 'Porteuse du lien B', 1);
        $linkB->emailCanonical = 'link-b@matrix.test';
        $blockB = new RegistrationBlock(HostedWorld::event($world, 'eventB'), $now);
        $blockB->emailCanonical = 'bloque-b@matrix.test';
        $em->persist($blockB);
        $world->set('registrationBlockB', $blockB);
        $em->flush();

        // ---- Jetons ---- émettre un lien révoque le précédent : l'expiré est ensuite dérévoqué.
        $world->set('unknownLinkToken', OpaqueToken::generate());
        $world->set('registrationRevokedToken', $links->issue($link, SignedLinkPurpose::Manage, $link->session->endsAt));
        $expired = $links->issue($link, SignedLinkPurpose::Manage, $now->modify('-1 hour'));
        $world->set('registrationExpiredToken', $expired);
        $world->set('registrationManageToken', $links->issue($link, SignedLinkPurpose::Manage, $link->session->endsAt));
        $em->getConnection()->update('signed_link', ['revoked_at' => null], ['token_hash' => OpaqueToken::hash($expired)]);
        $world->set('registrationConfirmToken', $links->issue($pending, SignedLinkPurpose::Confirm, $now->modify('+1 day')));
        $world->set('registrationConfirmExpiredToken', $links->issue($late, SignedLinkPurpose::Confirm, $now->modify('-1 minute')));
        $world->set('registrationManageTokenB', $links->issue($linkB, SignedLinkPurpose::Manage, $linkB->session->endsAt));
    }

    public function applyState(MatrixWorld $world, string $resource, string $state): bool
    {
        if (!\in_array($resource, self::RESOURCES, true)) {
            return false;
        }
        $world->em()->flush();
        $handled = true;
        match ($state) {
            'cancelled' => HostedWorld::update($world, 'registration', 'registrationA', ['status' => 'cancelled', 'cancelled_at' => HostedWorld::sql($world->now())]),
            'session_started' => HostedWorld::startSessionA($world),
            'registrations_closed' => HostedWorld::update($world, 'session', 'sessionA', ['registrations_open' => false]),
            'session_hidden' => HostedWorld::update($world, 'session', 'sessionA', ['visible' => false]),
            'session_full' => $world->em()->getConnection()->executeStatement("UPDATE session SET capacity = (SELECT SUM(party_size) FROM registration WHERE session_id = :id AND (status = 'confirmed' OR (status = 'pending' AND confirm_before > :now))) WHERE id = :id", ['id' => $world->scalar('sessionA'), 'now' => HostedWorld::sql($world->now())]),
            default => $handled = HostedWorld::eventState($world, $state),
        };
        $world->em()->clear();

        return $handled;
    }

    private function registration(MatrixWorld $world, string $name, string $session, string $label, int $partySize, RegistrationStatus $status = RegistrationStatus::Confirmed, RegistrationOrigin $origin = RegistrationOrigin::Public): Registration
    {
        $registration = new Registration(HostedWorld::object($world, $session, Session::class), $label, $partySize, $status, $origin, 'fr', $world->now());
        $world->em()->persist($registration);
        $world->set($name, $registration);

        return $registration;
    }
}
