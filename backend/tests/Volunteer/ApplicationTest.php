<?php

declare(strict_types=1);

namespace App\Tests\Volunteer;

use App\Account\Event\AccountEmailVerified;
use App\Entity\User;
use App\State\Proposal\ManagerDigest;
use App\State\Volunteer\UnconfirmedApplicationsPurge;
use App\State\Volunteer\VolunteerAccountHooks;
use App\Tests\Security\Matrix\Actor;
use App\Tests\Security\Tooling\RateLimits;
use App\Tests\Security\Tooling\Services;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Candidature publique, confirmation, rattachement au compte, résumé et cycle de vie du compte
 * (BEN-01 à BEN-03, CPT-06, CPT-08, NOTIF-06, SEC-04, SEC-09, SEC-22).
 */
final class ApplicationTest extends VolunteerApiTestCase
{
    private const string URL = '/api/public/events/festival-a/volunteers';

    /**
     * @param array<string, mixed> $body
     */
    private function apply(array $body, ?string $actor = null): void
    {
        (null === $actor ? $this->api->anonymous() : $this->actor($actor))->post(self::URL, $body + ['name' => 'Candidate']);
    }

    public function testAnonymousAnswersNeverRevealAnything(): void
    {
        $answers = [];
        // Inconnue, compte existant, candidature confirmée, candidature à confirmer, fiche manuelle.
        foreach (['inconnue@matrix.test', 'pa-owner@matrix.test', 'volunteer-link@matrix.test', 'volunteer-unconfirmed@matrix.test', 'user@matrix.test'] as $email) {
            $this->apply(['email' => $email]);
            self::assertStatus(201, $this->api, $email);
            $answers[$email] = $this->api->json();
            $sent = array_filter($this->emails(), static fn ($mail): bool => $mail->getTo()[0]->getAddress() === $email);
            self::assertCount(1, $sent, $email);
        }
        self::assertCount(1, array_unique(array_map(serialize(...), array_map(static fn (array $a): array => array_diff_key($a, ['@id' => 1]), $answers))));
        self::assertSame('confirmation_sent', $answers['inconnue@matrix.test']['outcome']);

        // La candidature confirmée n'a pas bougé ; celle à confirmer a été remplacée.
        self::assertSame('Bénévole sans compte', $this->column('volunteer', 'name', 'volunteerLinkA'));
        self::assertNull($this->column('volunteer', 'name', 'volunteerUnconfirmedA'));
        self::assertStatus(400, $this->link('view', ['token' => $this->token('volunteerConfirmToken')]));
    }

    public function testInvalidPayloadsAreRefusedTheSameWayForEveryAddress(): void
    {
        foreach (['inconnue@matrix.test', 'volunteer-link@matrix.test'] as $email) {
            $this->apply(['email' => $email, 'wishes' => [['postId' => $this->id('postA2'), 'shiftId' => $this->id('shiftA2')]]]);
            self::assertViolation($this->api, 'wishes[0].postId', 'post.unknown');
        }
        $this->apply([]);
        self::assertViolation($this->api, 'email', 'email.required');
        self::assertSame([], $this->emails());
    }

    public function testConfirmationThenManagement(): void
    {
        $this->apply(['email' => 'Nouvelle@Matrix.test', 'wishes' => [['postId' => $this->id('postA'), 'shiftId' => $this->id('shiftSelfA')]], 'availabilities' => [['startsAt' => $this->at('+0 hours'), 'endsAt' => $this->at('+8 hours')]]]);
        self::assertStatus(201, $this->api);
        self::assertSame(0, $this->api->dbInt('SELECT COUNT(*) FROM digest_item'), 'Rien pour les gestionnaires avant confirmation.');
        $confirm = $this->tokenMailedTo('nouvelle@matrix.test', 'link/volunteering-confirm');
        self::assertStatus(400, $this->link('update', ['token' => $confirm, 'name' => 'X']), 'Un lien de confirmation ne gère rien.');
        self::assertStatus(200, $this->link('confirm', ['token' => $confirm]));
        self::assertSame('pending', $this->api->json()['status']);
        self::assertSame(1, $this->api->dbInt("SELECT COUNT(*) FROM digest_item WHERE kind = 'new_volunteer'"));
        self::assertStatus(400, $this->link('confirm', ['token' => $confirm]), 'Usage unique.');
        $manage = $this->tokenMailedTo('nouvelle@matrix.test', 'link/volunteering');
        self::assertStatus(200, $this->link('view', ['token' => $manage]));
    }

    public function testConfirmingAttachesToTheVerifiedAccountOfThatAddress(): void
    {
        $this->apply(['email' => 'pa-owner@matrix.test']);
        self::assertSame(0, $this->api->dbInt('SELECT COUNT(*) FROM volunteer WHERE user_id = :id', ['id' => $this->id('userPA_OWNER')]));
        self::assertStatus(200, $this->link('confirm', ['token' => $this->tokenMailedTo('pa-owner@matrix.test', 'link/volunteering-confirm')]));
        self::assertSame(1, $this->api->dbInt('SELECT COUNT(*) FROM volunteer WHERE user_id = :id', ['id' => $this->id('userPA_OWNER')]));
    }

    public function testApplyingWithAnAccount(): void
    {
        $this->apply([], Actor::BE_ASSIGNED);
        self::assertConflict($this->api, 'already_applied');
        self::assertSame($this->id('volunteerA'), $this->api->json()['volunteerId']);

        // Une personne refusée peut recommencer (BEN-03) ; l'adresse vient du compte.
        $this->apply(['email' => 'autre@matrix.test'], Actor::BE_DECLINED);
        self::assertStatus(201, $this->api);
        self::assertSame('submitted', $this->api->json()['outcome']);
        self::assertSame('be-declined@matrix.test', $this->api->dbString('SELECT email_canonical FROM volunteer WHERE id = :id', ['id' => self::str($this->api->json()['volunteerId'])]));
        self::assertSame(['be-declined@matrix.test : Candidature bénévole enregistrée : Festival A'], $this->sent());
    }

    public function testHoneypotStoresNothing(): void
    {
        $count = $this->api->dbInt('SELECT COUNT(*) FROM volunteer');
        $this->apply(['email' => 'robot@matrix.test', 'website' => 'https://spam.invalid']);
        self::assertStatus(201, $this->api);
        self::assertSame('confirmation_sent', $this->api->json()['outcome']);
        self::assertSame([$count, []], [$this->api->dbInt('SELECT COUNT(*) FROM volunteer'), $this->emails()]);
    }

    public function testPublicFormIsLimitedPerAddress(): void
    {
        RateLimits::enable(static::getContainer(), 'public_form_ip');
        for ($i = 0; $i < RateLimits::limit('public_form_ip'); ++$i) {
            $this->apply(['email' => 'personne-'.$i.'@matrix.test']);
            self::assertStatus(201, $this->api);
        }
        $this->apply(['email' => 'de-trop@matrix.test']);
        self::assertStatus(429, $this->api);
    }

    public function testPublicPostsHideStaffingAndInternalPosts(): void
    {
        $this->api->anonymous()->get('/api/public/events/festival-a/volunteer-posts');
        self::assertStatus(200, $this->api);
        $ids = array_column($this->api->members(), 'id');
        self::assertContains($this->id('postA'), $ids);
        foreach (['postA2', 'postEmptyA', 'postB'] as $hidden) {
            self::assertNotContains($this->id($hidden), $ids);
        }
        self::assertStringNotContainsString($this->id('shiftPastA'), $this->api->content());
        self::assertStringNotContainsString('Consignes', $this->api->content());
        self::assertStringNotContainsString('Volunteers', $this->api->content());
    }

    public function testVerifyingAnAddressAttachesOnlyConfirmedApplications(): void
    {
        $user = $this->api->createUser('volunteer-link@matrix.test');
        $this->set('volunteer', 'volunteerManualA', ['email_canonical' => 'volunteer-link@matrix.test']);
        $this->set('volunteer', 'volunteerUnconfirmedA', ['email_canonical' => 'volunteer-link@matrix.test', 'status' => 'pending_confirmation', 'event_id' => $this->id('eventPastA')]);
        $user = $this->api->em()->find(User::class, $user->getId());
        self::assertInstanceOf(User::class, $user);
        Services::get(static::getContainer(), EventDispatcherInterface::class)->dispatch(new AccountEmailVerified($user));

        foreach (['volunteerLinkA', 'volunteerLinkB'] as $attached) {
            self::assertSame($user->getId()->toRfc4122(), $this->column('volunteer', 'user_id', $attached));
        }
        // SEC-22 : une fiche saisie par un gestionnaire n'est jamais rattachée d'office.
        self::assertNull($this->column('volunteer', 'user_id', 'volunteerManualA'));
        self::assertNull($this->column('volunteer', 'user_id', 'volunteerUnconfirmedA'));
        self::assertStatus(400, $this->link('view', ['token' => $this->token('volunteerManageToken')]), 'Lien révoqué au rattachement.');
    }

    public function testAccountDeletionAndExport(): void
    {
        $hooks = Services::get(static::getContainer(), VolunteerAccountHooks::class);
        self::assertSame([], [...$hooks->blockersFor($this->user(Actor::RE))], 'Deux responsables : rien ne bloque.');
        $blockers = [...$hooks->blockersFor($this->user(Actor::RE_OTHER))];
        self::assertSame(['sole_team_lead'], array_map(static fn ($b): string => $b->code, $blockers));

        $export = json_encode($hooks->export($this->user(Actor::BE_ASSIGNED)), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE);
        self::assertStringContainsString('be-assigned@matrix.test', $export);
        self::assertStringNotContainsString('Note interne', $export);

        $hooks->onAccountDeletion($this->user(Actor::BE_ASSIGNED));
        $this->api->em()->flush();
        $this->api->em()->clear();
        self::assertSame(User::DELETED_DISPLAY_NAME, $this->column('volunteer', 'name', 'volunteerA'));
        foreach (['user_id', 'email_canonical', 'phone', 'internal_notes', 'message', 'skills'] as $column) {
            self::assertNull($this->column('volunteer', $column, 'volunteerA'), $column);
        }
        self::assertSame(['resigned', 'done'], [$this->column('shift_assignment', 'status', 'assignmentA'), $this->column('shift_assignment', 'status', 'assignmentPastA')]);
    }

    public function testDigestGroupsNewsAndIsSentOncePerHour(): void
    {
        RateLimits::enable(static::getContainer(), 'manager_digest_event');
        $digest = Services::get(static::getContainer(), ManagerDigest::class);
        $this->apply([], Actor::PA_OWNER);
        $this->apply([], Actor::PA_OTHER);
        self::assertGreaterThan(0, $digest->send());
        $mails = array_values(array_filter($this->emails(), static fn ($mail): bool => 'ge@matrix.test' === $mail->getTo()[0]->getAddress()));
        self::assertCount(1, $mails);
        self::assertStringContainsString('Nouvelles candidatures bénévoles : 2', (string) $mails[0]->getTextBody());
        $this->apply([], Actor::USER);
        self::assertSame(0, $digest->send(), 'Une fois par heure au plus.');
        self::assertSame(1, $this->api->dbInt('SELECT COUNT(*) FROM digest_item WHERE sent_at IS NULL'));
    }

    public function testExpiredUnconfirmedApplicationsArePurged(): void
    {
        self::assertSame(1, Services::get(static::getContainer(), UnconfirmedApplicationsPurge::class)());
        self::assertNull($this->column('volunteer', 'name', 'volunteerUnconfirmedExpiredA'));
        self::assertNotNull($this->column('volunteer', 'name', 'volunteerUnconfirmedA'));
    }
}
