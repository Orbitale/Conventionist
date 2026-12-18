<?php

declare(strict_types=1);

namespace App\Tests\Security\Review;

use App\Tests\Security\Matrix\Actor;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Revue de sécurité — cloisonnement. Non-régression des défauts (docs/reviews/security.md).
 */
final class IsolationReviewTest extends ReviewTestCase
{
    /**
     * S-04 : INS-04 veut une réponse identique qu'une adresse soit déjà inscrite ou non. La jauge
     * publique, elle, ne bouge que si l'adresse ne l'était pas.
     */
    #[DataProvider('knownAddresses')]
    public function testPublicGaugeDoesNotRevealWhetherAnAddressIsRegistered(string $known): void
    {
        $this->sql("DELETE FROM registration WHERE status = 'pending'");
        $deltas = [];
        foreach ([$known, 'jamais-vue@example.test'] as $index => $email) {
            $server = ['REMOTE_ADDR' => '203.0.113.'.(10 + $index)];
            $this->api->client->setServerParameters($server);
            $before = $this->seatsLeft();
            $this->api->anonymous()->post('/api/public/sessions/'.$this->id('sessionA').'/registrations', ['name' => 'Curieuse', 'partySize' => 1, 'email' => $email]);
            self::assertStatus(201, $this->api);
            $deltas[] = $before - $this->seatsLeft();
        }
        self::assertSame($deltas[1], $deltas[0], \sprintf('« %s » : la jauge publique varie de %d, contre %d pour une adresse inconnue.', $known, $deltas[0], $deltas[1]));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function knownAddresses(): iterable
    {
        yield 'déjà inscrite' => ['link-valid@matrix.test'];
        yield 'bloquée' => ['bloque@matrix.test'];
    }

    /**
     * S-05 : un gestionnaire invite un second compte à lui, est retiré, puis accepte : il redevient
     * gestionnaire. Une invitation doit tomber avec les droits de qui l'a envoyée.
     */
    #[DataProvider('managedObjects')]
    public function testInvitationFallsWithTheRemovedInviter(string $inviter, string $remover, string $type, string $target, string $removePath, string $removed, string $readPath): void
    {
        $second = $this->api->createUser('second-compte@example.test');
        $token = $this->inviteAs($inviter, $type, $this->id($target), 'second-compte@example.test');
        $row = $this->api->dbString($removed, ['user' => $this->id('user'.$inviter), 'target' => $this->id($target)]);
        $this->actor($remover)->delete($removePath.$row);
        self::assertContains($this->httpStatus(), [200, 204], $this->rawBody());
        $this->actor($inviter)->get($readPath.$this->id($target));
        self::assertStatus(404, $this->api, 'témoin : le retrait est effectif');

        $this->api->as($second)->post('/api/invitations/accept', ['token' => $token]);
        $accepted = $this->httpStatus();
        $this->api->as($second)->get($readPath.$this->id($target));
        self::assertSame(404, $this->httpStatus(), \sprintf('Acceptation : %d ; le second compte de la personne retirée gère de nouveau l\'objet.', $accepted));
    }

    /**
     * @return iterable<string, array{string, string, string, string, string, string, string}>
     */
    public static function managedObjects(): iterable
    {
        yield 'évènement' => [Actor::GE, Actor::SA, 'event_manager', 'eventA', '/api/event-managers/', 'SELECT id FROM event_manager WHERE user_id = :user AND event_id = :target', '/api/events/'];
        yield 'lieu' => [Actor::GL, Actor::SA, 'venue_manager', 'venueA', '/api/venue-managers/', 'SELECT id FROM venue_manager WHERE user_id = :user AND venue_id = :target', '/api/venues/'];
    }

    /**
     * S-05 : toutes les invitations de la personne retirée tombent, celles des autres restent.
     */
    public function testRemovalRevokesEveryPendingInvitationOfTheInviter(): void
    {
        $this->inviteAs(Actor::GE, 'event_manager', $this->id('eventA'), 'un@example.test');
        $this->inviteAs(Actor::GE, 'team_lead', $this->id('teamA'), 'deux@example.test');
        $ge = ['user' => $this->id('user'.Actor::GE)];
        $row = $this->api->dbString('SELECT id FROM event_manager WHERE user_id = :user AND event_id = :target', $ge + ['target' => $this->id('eventA')]);
        $others = "SELECT COUNT(*) FROM invitation WHERE status = 'pending' AND inviter_id IS DISTINCT FROM :user";
        $before = $this->api->dbInt($others, $ge);
        $this->actor(Actor::SA)->delete('/api/event-managers/'.$row);
        self::assertContains($this->httpStatus(), [200, 204], $this->rawBody());
        self::assertSame(2, $this->api->dbInt("SELECT COUNT(*) FROM invitation WHERE status = 'revoked' AND email IN ('un@example.test', 'deux@example.test')"));
        self::assertSame($before, $this->api->dbInt($others, $ge));
    }

    /** S-05 : le droit de l'auteur est relu à l'acceptation, même perdu sans passer par un retrait. */
    public function testAcceptanceChecksTheInviterAgain(): void
    {
        $guest = $this->api->createUser('invitee@example.test');
        $token = $this->inviteAs(Actor::GE, 'team_lead', $this->id('teamA'), 'invitee@example.test');
        $this->sql('DELETE FROM event_manager WHERE user_id = :user', ['user' => $this->id('user'.Actor::GE)]);
        $this->api->as($guest)->post('/api/invitations/accept', ['token' => $token]);
        self::assertStatus(400, $this->api);
        self::assertSame('invalid_token', $this->api->code());
        self::assertSame(0, $this->api->dbInt('SELECT COUNT(*) FROM team_lead WHERE user_id = :id', ['id' => $guest->getId()->toRfc4122()]));
        self::assertSame(1, $this->api->dbInt("SELECT COUNT(*) FROM invitation WHERE status = 'revoked' AND email = 'invitee@example.test'"));
    }

    /**
     * S-06 : SEC-11, un retrait prend effet immédiatement. Un animateur retiré de son activité garde
     * l'accès aux inscrits des séances d'un évènement terminé (et des séances annulées).
     */
    #[DataProvider('frozenSessions')]
    public function testRemovedHostNoLongerReadsAttendees(string $state): void
    {
        $session = $this->id('sessionA');
        if ('terminé' === $state) {
            $this->sql("UPDATE event SET starts_at = '2027-03-10 10:00:00+00', ends_at = '2027-03-12 10:00:00+00' WHERE id = :id", ['id' => $this->id('eventA')]);
        } else {
            $this->sql("UPDATE session SET status = 'cancelled' WHERE id = :id", ['id' => $session]);
        }
        $this->actor(Actor::CO_HOST)->get('/api/sessions/'.$session.'/attendees');
        self::assertStatus(200, $this->api, 'témoin : animateur validé');

        $this->actor(Actor::AN)->delete('/api/activity-hosts/'.$this->id('activityHostCoA'));
        self::assertContains($this->httpStatus(), [200, 204], $this->rawBody());

        $this->actor(Actor::CO_HOST)->get('/api/sessions/'.$session.'/attendees');
        self::assertStatus(404, $this->api, 'L\'animateur retiré lit encore les noms des inscrits.');
        // L'historique garde son nom, sans lien vers le compte.
        self::assertSame(1, $this->api->dbInt("SELECT COUNT(*) FROM session_host WHERE session_id = :id AND user_id IS NULL AND display_name <> ''", ['id' => $session]));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function frozenSessions(): iterable
    {
        yield 'évènement terminé' => ['terminé'];
        yield 'séance annulée' => ['annulée'];
    }

    /** Témoin de S-06 : sur une séance planifiée à venir, le retrait est immédiat. */
    public function testRemovedHostLosesRunningSessions(): void
    {
        $this->actor(Actor::AN)->delete('/api/activity-hosts/'.$this->id('activityHostCoA'));
        self::assertContains($this->httpStatus(), [200, 204]);
        $this->actor(Actor::CO_HOST)->get('/api/sessions/'.$this->id('sessionA').'/attendees');
        self::assertStatus(404, $this->api);
    }

    /**
     * S-09 : BENO-09, un responsable ne voit que les bénévoles acceptés : la réponse sur une fiche en
     * attente ou refusée ne doit pas différer de celle d'une fiche inconnue.
     */
    #[DataProvider('hiddenVolunteers')]
    public function testTeamLeadDoesNotLearnTheStatusOfAHiddenApplication(string $volunteer): void
    {
        $path = '/api/volunteer-shifts/'.$this->id('shiftFreeA').'/assignments';
        $this->actor(Actor::RE)->get('/api/volunteers/'.$this->id($volunteer));
        self::assertSame(404, $this->httpStatus(), 'témoin : fiche invisible au responsable');
        $this->actor(Actor::RE)->post($path, ['volunteerId' => '01890000-0000-7000-8000-000000000000']);
        $unknown = [$this->httpStatus(), $this->rawBody()];
        $this->actor(Actor::RE)->post($path, ['volunteerId' => $this->id($volunteer)]);
        self::assertSame($unknown, [$this->httpStatus(), $this->rawBody()]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function hiddenVolunteers(): iterable
    {
        yield 'en attente' => ['volunteerPendingA'];
        yield 'refusée' => ['volunteerDeclinedA'];
    }

    /**
     * S-10 : SEC-29, un nom contenant une URL ou un caractère de direction est refusé partout.
     */
    #[DataProvider('forbiddenNames')]
    public function testObjectNamesRefuseUrlsAndDirectionCharacters(string $name): void
    {
        $accepted = [];
        $this->actor(Actor::SA)->post('/api/venues', ['name' => $name, 'address' => '1 rue X']);
        $accepted['lieu'] = $this->httpStatus();
        $this->actor(Actor::AD_GL)->post('/api/events', ['name' => $name, 'venueId' => $this->id('venueA'), 'startsAt' => $this->id('newEventStartsAt'), 'endsAt' => $this->id('newEventEndsAt'), 'timezone' => 'Europe/Paris']);
        $accepted['évènement'] = $this->httpStatus();
        $this->actor(Actor::AN)->post('/api/activities', ['name' => $name, 'type' => 'workshop']);
        $accepted['activité'] = $this->httpStatus();
        $this->actor(Actor::GE)->post('/api/time-slots/'.$this->id('timeSlotEmptyA').'/organization-session', ['name' => $name, 'type' => 'workshop']);
        $accepted['séance'] = $this->httpStatus();
        $this->actor(Actor::GE)->post('/api/events/'.$this->id('eventA').'/volunteer-posts', ['name' => $name]);
        $accepted['poste'] = $this->httpStatus();

        self::assertSame([], array_filter($accepted, static fn (int $status): bool => $status < 300));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function forbiddenNames(): iterable
    {
        yield 'domaine et chemin' => ['Gagnez sur evil.example.com/prix'];
        yield 'domaine seul' => ['Gagnez sur evil-example.com'];
        yield 'adresse IP' => ['Voir 203.0.113.5/prix'];
        yield 'domaine et port' => ['Voir evil.example:8080'];
        yield 'domaine accentué' => ['Voir évil.example/prix'];
        yield 'autre schéma' => ['Voir ftp://evil.example'];
        yield 'marque arabe' => ["Atelier\u{061C}gpj.exe"];
        yield 'séparateur de ligne' => ["Atelier\u{2028}Cliquez ici"];
    }

    /** S-10 : un point ne fait pas une adresse web ; ces noms restent permis. */
    #[DataProvider('ordinaryNames')]
    public function testOrdinaryNamesAreAccepted(string $name): void
    {
        $this->actor(Actor::SA)->post('/api/venues', ['name' => $name, 'address' => '1 rue X']);
        self::assertStatus(201, $this->api, $name);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function ordinaryNames(): iterable
    {
        foreach (['Dr. Martin', 'J.-P. Dupont', 'St. Louis', 'St.Louis', 'A.R.T.', 'Atelier de 1.5 h', 'Initiation : 1.5h/2h', 'Salle n°2/3', 'M.Dupont', 'Ludo & Co.', '山田 太郎', 'Ольга Иванова', 'محمد علي', 'Ζωή', 'D&D 5.5', 'Version 2.0.1', 'etc.'] as $name) {
            yield $name => [$name];
        }
    }

    /** Témoin de S-10 : les formes évidentes sont refusées. */
    public function testObviousUrlsAreRefusedInObjectNames(): void
    {
        foreach (['https://evil.example', 'www.evil.example', "a\u{202E}b", "a\nb"] as $name) {
            $this->actor(Actor::SA)->post('/api/venues', ['name' => $name, 'address' => '1 rue X']);
            self::assertStatus(422, $this->api, $name);
        }
    }

    /**
     * Anonyme, une écriture répond la même chose que l'objet existe ou non.
     */
    #[DataProvider('writes')]
    public function testAnonymousWriteDoesNotRevealObjects(string $method, string $path, string $object): void
    {
        $answers = [];
        foreach ([$this->id($object), '01890000-0000-7000-8000-000000000000'] as $id) {
            $this->api->anonymous()->request($method, \sprintf($path, $id), []);
            $answers[] = $this->httpStatus();
        }
        self::assertSame([401, 401], $answers);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function writes(): iterable
    {
        yield 'PUT évènement' => ['PUT', '/api/events/%s', 'eventA2'];
        yield 'DELETE lieu' => ['DELETE', '/api/venues/%s', 'venueSpareA'];
        yield 'DELETE bénévole' => ['DELETE', '/api/volunteers/%s', 'volunteerA'];
        yield 'POST accepter' => ['POST', '/api/volunteers/%s/accept', 'volunteerPendingA'];
        yield 'GET séance' => ['GET', '/api/sessions/%s', 'sessionA'];
    }

    /**
     * O-1 : ouvrir ou fermer les inscriptions rend à l'animateur sa propre vue, rien de plus.
     */
    public function testAHostTogglingRegistrationsGetsTheHostView(): void
    {
        $this->actor(Actor::AN)->get('/api/sessions/'.$this->id('sessionA').'/host-view');
        $host = array_keys($this->api->json());
        $this->actor(Actor::AN)->post('/api/sessions/'.$this->id('sessionA').'/close-registrations', ['version' => 1]);
        self::assertStatus(200, $this->api);
        self::assertEqualsCanonicalizing($host, array_keys($this->api->json()));
        self::assertStringNotContainsString('@matrix.test', $this->rawBody());
    }

    /** L'animateur ne ferme ni n'ouvre rien quand le réglage est coupé ou l'évènement dépublié. */
    public function testHostCannotToggleRegistrationsOutsideHisRights(): void
    {
        $path = '/api/sessions/'.$this->id('sessionA').'/close-registrations';
        $this->sql('UPDATE event SET hosts_manage_registrations = false WHERE id = :id', ['id' => $this->id('eventA')]);
        $this->actor(Actor::AN)->post($path, ['version' => 1]);
        self::assertStatus(404, $this->api);
        $this->sql("UPDATE event SET hosts_manage_registrations = true, status = 'draft' WHERE id = :id", ['id' => $this->id('eventA')]);
        $this->actor(Actor::AN)->post($path, ['version' => 1]);
        self::assertStatus(404, $this->api);
        $this->actor(Actor::AN_OTHER)->post($path, ['version' => 1]);
        self::assertStatus(404, $this->api);
    }

    /** Un rôle retiré pendant la session cesse aussitôt, sans nouvelle connexion (SEC-11). */
    public function testContextualRolesAreReadAgainAtEachRequest(): void
    {
        foreach ([Actor::GE => ['event_manager', 'event_id', 'eventA', '/api/events/%s/registrations'], Actor::GL => ['venue_manager', 'venue_id', 'venueA', '/api/venues/%s'], Actor::RE => ['team_lead', 'team_id', 'teamA', null]] as $actor => [$table, $column, $target, $path]) {
            $path = null === $path ? '/api/events/'.$this->id('eventA').'/volunteer-posts' : \sprintf($path, $this->id($target));
            $this->actor($actor)->get($path);
            self::assertStatus(200, $this->api, $actor);
            $this->sql(\sprintf('DELETE FROM %s WHERE user_id = :user AND %s = :target', $table, $column), ['user' => $this->id('user'.$actor), 'target' => $this->id($target)]);
            $this->api->get($path);
            self::assertStatus(404, $this->api, $actor);
        }
    }

    /** Paramètres de liste hostiles : jamais d'erreur 500, jamais une ligne de B. */
    #[DataProvider('hostileQueries')]
    public function testHostileListParametersLeakNothing(string $query): void
    {
        foreach (['registrations', 'registrants', 'volunteers', 'proposals', 'volunteer-shifts', 'sessions', 'time-slots', 'audit-logs', 'shift-assignments'] as $list) {
            $this->actor(Actor::GE)->get('/api/events/'.$this->id('eventA').'/'.$list.'?'.str_replace('@eventB', $this->id('eventB'), $query));
            self::assertLessThan(500, $this->httpStatus(), $list.' '.$this->rawBody());
            // Les adresses de la réponse répètent la requête : elles ne viennent pas de la base.
            $data = (string) preg_replace('/"view":\{[^}]*\}|"@id":"[^"]*"/', '', $this->rawBody());
            self::assertStringNotContainsString($this->id('eventB'), $data, $list);
            self::assertStringNotContainsString('Participante B', $this->rawBody());
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function hostileQueries(): iterable
    {
        yield 'injection' => ['search='.rawurlencode("' OR 1=1 --").'&status='.rawurlencode("accepted') OR ('1'='1")];
        yield 'tri libre' => ['order[user.password]=asc&sort='.rawurlencode('id; DROP TABLE x')];
        yield 'filtre d\'évènement' => ['eventId=@eventB&event=@eventB&id=@eventB'];
        yield 'tableaux' => ['search[]=x&status[]=y&page[]=1&itemsPerPage[]=9'];
        yield 'pagination' => ['page=-1&itemsPerPage=1000000'];
        yield 'jokers' => ['search=%25%25_%5C'];
        yield 'octets invalides' => ['search=%ff%fe'];
        yield 'octet nul' => ['search=a%00b'];
        yield 'identifiants malformés' => ['sessionId=abc&teamId=abc&postId=abc&volunteerId=abc'];
    }

    /** `all=true` est réservé au super-administrateur : sans effet, ou refusé, pour les autres. */
    public function testAllFlagDoesNotWidenLists(): void
    {
        foreach ([Actor::GE, Actor::GL, Actor::AD, Actor::USER] as $actor) {
            foreach (['/api/events?all=true', '/api/venues?all=true'] as $path) {
                $this->actor($actor)->get($path);
                self::assertLessThan(500, $this->httpStatus());
                self::assertStringNotContainsString($this->id(str_contains($path, 'venues') ? 'venueB' : 'eventB'), $this->rawBody(), $actor.' '.$path);
            }
        }
    }

    private function seatsLeft(): int
    {
        $this->api->anonymous()->get('/api/public/sessions/'.$this->id('sessionA'));
        self::assertStatus(200, $this->api);
        $left = $this->api->json()['seatsLeft'] ?? null;
        self::assertIsInt($left);

        return $left;
    }
}
