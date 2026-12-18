<?php

declare(strict_types=1);

namespace App\Tests\Security\World;

use App\Account\Invitation\Testing\SandboxInvitationType;
use App\Account\Mail\EmailBlockList;
use App\Account\Session\Transport;
use App\Account\Token\AccountTokenManager;
use App\Account\Token\AccountTokenPurpose;
use App\Entity\AuthSession;
use App\Entity\Enum\EventStatus;
use App\Entity\Event;
use App\Entity\EventManager;
use App\Entity\Invitation;
use App\Entity\TeamLead;
use App\Entity\Venue;
use App\Entity\VenueAuthorizedOrganizer;
use App\Entity\VenueManager;
use App\Entity\VolunteerTeam;
use App\Security\Token\OpaqueToken;
use App\Tests\Security\Matrix\Actor;
use App\Tests\Security\Tooling\ApiTester;
use App\Tests\Security\Tooling\Services;

/**
 * Socle du monde de référence (C1) : un compte et deux sessions (site, application) par acteur,
 * les lieux, évènements et équipes des associations A et B avec leurs rôles contextuels, et les
 * jetons de compte. Les chantiers de domaine complètent (activités, séances, inscriptions,
 * candidatures, propositions…) et rattachent leurs objets aux comptes déjà créés.
 */
final class AccountWorldContributor implements WorldContributor
{
    public function order(): int
    {
        return 0;
    }

    public function build(MatrixWorld $world): void
    {
        $api = $world->api;
        $now = $world->now();

        foreach (Actor::all() as $actor) {
            if (\in_array($actor, [Actor::ANON, Actor::LINK_VALID, Actor::LINK_OTHER, Actor::LINK_EXPIRED], true)) {
                $world->registerSession($actor, null, null);
                continue;
            }

            $user = $api->createUser(
                strtolower(str_replace('_', '-', $actor)).'@matrix.test',
                Actor::globalRoles($actor),
                displayName: 'Acteur '.$actor,
                totp: Actor::SA === $actor,
            );
            $world->set('user'.$actor, $user);
            $world->registerSession($actor, $api->openSession($user, Transport::Web), $api->openSession($user, Transport::App));
        }

        // États de compte posés après l'ouverture des sessions : le jeton est antérieur.
        $connection = $world->em()->getConnection();
        $connection->update('app_user', ['verified_at' => null], ['id' => $world->user(Actor::UNVERIFIED)->getId()->toRfc4122()]);
        $connection->update('app_user', ['disabled_at' => $now->format('Y-m-d H:i:s')], ['id' => $world->user(Actor::DISABLED)->getId()->toRfc4122()]);
        $connection->update('auth_session', ['revoked_at' => $now->format('Y-m-d H:i:s')], ['user_id' => $world->user(Actor::REVOKED)->getId()->toRfc4122()]);
        $world->em()->clear();

        $this->buildAssociations($world);
        $this->buildAccountTokens($world);
        $this->buildInvitation($world);
    }

    /**
     * Une session de plus pour USER (à révoquer) et une invitation en attente, du type de test
     * (`test_sandbox`) : GL invite PA_OWNER dans son « atelier ».
     */
    private function buildInvitation(MatrixWorld $world): void
    {
        $em = $world->em();
        $now = $world->now();

        $spare = new AuthSession($world->user(Actor::USER), OpaqueToken::hash(OpaqueToken::generate()), Transport::App, 'Autre appareil', $now);
        $em->persist($spare);
        $world->set('spareSessionOfUSER', $spare);

        $token = OpaqueToken::generate();
        $invitation = new Invitation(SandboxInvitationType::CODE, $world->user(Actor::GL)->getId(), 'Atelier de test', 'pa-owner@matrix.test', $world->user(Actor::GL), OpaqueToken::hash($token), $now, $now->modify('+7 days'));
        $em->persist($invitation);
        $em->flush();
        $world->set('sandboxInvitation', $invitation);
        $world->set('sandboxInvitationToken', $token);
        $world->set('sandboxType', SandboxInvitationType::CODE);

        $blockList = Services::get($world->container, EmailBlockList::class);
        $world->set('unsubscribeToken', $blockList->unsubscribeToken('quelquun@matrix.test'));
        $world->set('totpCode', ApiTester::totpCode());
        $world->set('password', ApiTester::PASSWORD);
        $world->set('spareSessionFingerprint', $spare->getTokenHash());
    }

    public function applyState(MatrixWorld $world, string $resource, string $state): bool
    {
        if ('instance' === $resource && 'registration_closed' === $state) {
            $world->em()->getConnection()->executeStatement(
                "INSERT INTO instance_settings (id, name, default_locale, updated_at, legal_notice, privacy_policy, registration_open, service_worker_enabled, version)
                 VALUES (1, 'Conventionist', 'fr', :now, '', '', false, true, 1) ON CONFLICT (id) DO UPDATE SET registration_open = false",
                ['now' => $world->now()->format('Y-m-d H:i:s')],
            );

            return true;
        }

        return false;
    }

    /**
     * Associations symétriques : A (lieu, évènement publié, second évènement en brouillon, deux
     * équipes) et B (lieu, évènement publié, équipe).
     */
    private function buildAssociations(MatrixWorld $world): void
    {
        $em = $world->em();
        $now = $world->now();
        $starts = $now->modify('+30 days');

        $venueA = new Venue('Maison des associations A', '1 rue de la Paix, Ville A', $now);
        $venueB = new Venue('Maison des associations B', '2 rue de la Gare, Ville B', $now);
        $eventA = new Event($venueA, 'Festival A', 'festival-a', $starts, $starts->modify('+2 days'), 'Europe/Paris', $now);
        $eventA->status = EventStatus::Published;
        $eventA2 = new Event($venueA, 'Rencontres A (brouillon)', 'rencontres-a', $starts->modify('+60 days'), $starts->modify('+61 days'), 'Europe/Paris', $now);
        $eventB = new Event($venueB, 'Festival B', 'festival-b', $starts, $starts->modify('+2 days'), 'Europe/Paris', $now);
        $eventB->status = EventStatus::Published;
        $teamA = new VolunteerTeam($eventA, 'Accueil A', '#1f77b4');
        $teamA2 = new VolunteerTeam($eventA, 'Logistique A', '#2ca02c');
        $teamB = new VolunteerTeam($eventB, 'Accueil B', '#1f77b4');

        foreach (['venueA' => $venueA, 'venueB' => $venueB, 'eventA' => $eventA, 'eventA2' => $eventA2, 'eventB' => $eventB, 'teamA' => $teamA, 'teamA2' => $teamA2, 'teamB' => $teamB] as $name => $object) {
            $em->persist($object);
            $world->set($name, $object);
        }

        $em->persist(new VenueManager($venueA, $world->user(Actor::GL), $now));
        $em->persist(new VenueManager($venueA, $world->user(Actor::AD_GL), $now));
        $em->persist(new VenueManager($venueB, $world->user(Actor::GL_OTHER), $now));
        $em->persist(new VenueAuthorizedOrganizer($venueA, $world->user(Actor::ORGANIZER), $now));
        $em->persist(new EventManager($eventA, $world->user(Actor::GE), $now));
        $em->persist(new EventManager($eventA2, $world->user(Actor::GE_OTHER), $now));
        $em->persist(new EventManager($eventB, $world->user(Actor::GE_OTHER_VENUE), $now));
        $em->persist(new TeamLead($teamA, $world->user(Actor::RE), $now));
        $em->persist(new TeamLead($teamA, $world->user(Actor::RE_VOLUNTEER), $now));
        $em->persist(new TeamLead($teamA2, $world->user(Actor::RE_OTHER), $now));
        $em->flush();
    }

    /**
     * Jetons de liens de compte valides, pour exercer les opérations publiques « par jeton ».
     */
    private function buildAccountTokens(MatrixWorld $world): void
    {
        $tokens = Services::get($world->container, AccountTokenManager::class);

        $world->set('verifyToken', $tokens->issue(AccountTokenPurpose::VerifyEmail, $world->user(Actor::UNVERIFIED)));
        $world->set('verifyPassword', ApiTester::PASSWORD);
        $world->set('resetToken', $tokens->issue(AccountTokenPurpose::ResetPassword, $world->user(Actor::PA_OTHER)));
        $world->set('accountInvitationToken', $tokens->issue(AccountTokenPurpose::AccountInvitation, null, [
            'email' => 'invitee@matrix.test', 'displayName' => 'Invitée', 'role' => 'none', 'locale' => 'fr', 'invitedBy' => $world->user(Actor::SA)->getId()->toRfc4122(),
        ]));
        $world->set('emailChangeConfirmToken', $tokens->issue(AccountTokenPurpose::EmailChangeConfirm, $world->user(Actor::PA_OTHER), ['newEmail' => 'pa-other-new@matrix.test']));
        $world->set('emailChangeCancelToken', $tokens->issue(AccountTokenPurpose::EmailChangeCancel, $world->user(Actor::PA_OTHER), ['oldEmail' => 'pa-other@matrix.test', 'newEmail' => 'pa-other-new@matrix.test']));
    }
}
