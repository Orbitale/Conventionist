<?php

declare(strict_types=1);

namespace App\Tests\Demo;

use App\DataFixtures\LiveEventFixtures;
use App\Tests\Security\Tooling\UploadFixtures;
use Symfony\Component\Uid\Uuid;

/**
 * DEMO-03, SEC-19 : ce que le mode démonstration change pour les visiteurs, sur les données d'exemple.
 * Les verrous des comptes et des réglages sont testés par `tests/Instance/DemoModeTest.php`.
 */
final class DemoRestrictionsTest extends DemoTestCase
{
    private const string MAIN = 'festival-des-mondes-imaginaires';

    protected function setUp(): void
    {
        parent::setUp();
        if (0 === $this->api->dbInt('SELECT COUNT(*) FROM app_user')) {
            $this->loadExampleData();
        }
    }

    private function register(string $email): void
    {
        $id = $this->api->dbString("SELECT s.id FROM session s JOIN event e ON e.id = s.event_id WHERE e.slug = :slug AND s.title = 'Concert de musiques de films'", ['slug' => self::MAIN]);
        $this->api->anonymous()->post('/api/public/sessions/'.$id.'/registrations', ['name' => 'Visiteuse', 'email' => $email, 'locale' => 'fr']);
    }

    private function apply(string $email): void
    {
        $this->api->anonymous()->post('/api/public/events/'.self::MAIN.'/volunteers', ['name' => 'Visiteur', 'email' => $email, 'anywhere' => true, 'locale' => 'fr']);
    }

    /** Jeton du `demoLink` de la dernière réponse, qui doit mener à cette page du site. */
    private function demoToken(string $page): string
    {
        $link = $this->api->json()['demoLink'] ?? null;
        self::assertIsString($link);
        self::assertSame(1, preg_match('~^http://localhost/fr/'.preg_quote($page, '~').'#token=(.+)$~', $link, $m), $link);

        return rawurldecode($m[1]);
    }

    /**
     * Parcours complet sans compte : le lien que l'e-mail aurait contenu est rendu à l'écran.
     */
    public function testRegistrationWithoutAccountUsesTheDemoLink(): void
    {
        $this->register('visiteuse@demo.invalid');
        self::assertStatus(201, $this->api);
        $token = $this->demoToken('link/registration-confirm');

        $this->api->post('/api/public/registration-links/confirm', ['token' => $token]);
        self::assertStatus(200, $this->api);
        self::assertSame(1, $this->api->dbInt("SELECT COUNT(*) FROM registration WHERE email_canonical = 'visiteuse@demo.invalid' AND status = 'confirmed'"));

        // « Retrouver mes inscriptions » : même principe.
        $this->api->post('/api/public/registration-links/recover', ['email' => 'visiteuse@demo.invalid']);
        self::assertStatus(202, $this->api);
        $this->api->post('/api/public/registration-links/view', ['token' => $this->demoToken('link/registration')]);
        self::assertStatus(200, $this->api);

        self::assertCount(0, $this->emails());
    }

    public function testVolunteerApplicationWithoutAccountUsesTheDemoLink(): void
    {
        $this->apply('visiteur@demo.invalid');
        self::assertStatus(201, $this->api);
        $token = $this->demoToken('link/volunteering-confirm');

        $this->api->post('/api/public/volunteer-links/confirm', ['token' => $token]);
        self::assertStatus(200, $this->api);
        self::assertSame(1, $this->api->dbInt("SELECT COUNT(*) FROM volunteer WHERE email_canonical = 'visiteur@demo.invalid' AND status = 'pending'"));
        self::assertCount(0, $this->emails());
    }

    public function testRegistrationRefusesRealAddresses(): void
    {
        $this->register('vraie.personne@example.org');
        self::assertStatus(422, $this->api);
        self::assertStringContainsString('email.demo_domain', $this->api->content());
        self::assertSame(0, $this->api->dbInt("SELECT COUNT(*) FROM registration WHERE email_canonical = 'vraie.personne@example.org'"));
    }

    public function testVolunteerApplicationRefusesRealAddresses(): void
    {
        $this->apply('vraie.personne@example.org');
        self::assertStatus(422, $this->api);
        self::assertStringContainsString('email.demo_domain', $this->api->content());
        self::assertSame(0, $this->api->dbInt("SELECT COUNT(*) FROM volunteer WHERE email_canonical = 'vraie.personne@example.org'"));
    }

    /**
     * Un visiteur ne retire pas un autre compte de démonstration d'un lieu ; il peut se retirer lui-même.
     */
    public function testDemoAccountsCannotBeRemovedFromAVenue(): void
    {
        $venue = $this->api->dbString('SELECT m.venue_id FROM venue_manager m JOIN app_user u ON u.id = m.user_id WHERE u.demo = true LIMIT 1');
        $manager = $this->account('GL');
        $other = $this->account('PA');
        $connection = $this->api->em()->getConnection();
        $connection->executeStatement('DELETE FROM venue_manager WHERE venue_id = :v', ['v' => $venue]);
        $connection->executeStatement('DELETE FROM venue_authorized_organizer WHERE venue_id = :v AND user_id = :u', ['v' => $venue, 'u' => $other->getId()->toRfc4122()]);
        $rows = [];
        foreach ([['venue_manager', $manager], ['venue_manager', $other], ['venue_authorized_organizer', $other]] as [$table, $user]) {
            $rows[] = $id = Uuid::v7()->toRfc4122();
            $connection->insert($table, ['id' => $id, 'venue_id' => $venue, 'user_id' => $user->getId()->toRfc4122(), 'added_at' => '2027-03-01 00:00:00+00']);
        }
        $this->api->em()->clear();

        foreach (['/api/venue-managers/'.$rows[1], '/api/venue-authorized-organizers/'.$rows[2]] as $path) {
            $this->api->as($this->account('GL'))->delete($path);
            self::assertStatus(403, $this->api, $path);
            self::assertSame('demo_locked', $this->api->code());
        }
        $this->api->delete('/api/venue-managers/'.$rows[0]);
        self::assertStatus(204, $this->api);
    }

    /**
     * Un compte de démonstration est partagé : un visiteur ne déconnecte que lui-même.
     */
    public function testAVisitorCannotDisconnectAnotherVisitor(): void
    {
        $account = $this->account('PA');
        $other = $this->api->openSession($account);
        $otherId = $this->api->dbString('SELECT id FROM auth_session ORDER BY id DESC LIMIT 1');
        $this->api->as($account);
        $ownId = $this->api->dbString('SELECT id FROM auth_session ORDER BY id DESC LIMIT 1');
        self::assertNotSame($otherId, $ownId);
        $own = $this->api->token();

        $this->api->delete('/api/me/auth-sessions/'.$otherId);
        self::assertStatus(403, $this->api);
        self::assertSame('demo_locked', $this->api->code());
        $this->api->withToken($other)->get('/api/me');
        self::assertStatus(200, $this->api);

        $this->api->withToken($own)->delete('/api/me/auth-sessions/'.$ownId);
        self::assertStatus(204, $this->api);
        $this->api->withToken($own)->get('/api/me');
        self::assertStatus(401, $this->api);
    }

    /**
     * Hors démonstration, le champ n'existe pas et l'e-mail part.
     */
    public function testNoDemoLinkOutsideDemoMode(): void
    {
        $this->restart(false);

        $this->register('visiteuse@example.test');
        self::assertStatus(201, $this->api);
        self::assertArrayNotHasKey('demoLink', $this->api->json());
        self::assertCount(1, $this->emails());

        $this->apply('visiteur@example.test');
        self::assertStatus(201, $this->api);
        self::assertArrayNotHasKey('demoLink', $this->api->json());
    }

    /**
     * Les décisions qui préviennent quelqu'un n'envoient rien non plus.
     */
    public function testDecisionsSendNoEmail(): void
    {
        $this->api->as($this->account('GE'))->get('/api/events');
        $this->api->get('/api/events/'.$this->memberId('slug', self::MAIN).'/volunteers');
        $volunteer = array_find($this->api->members(), static fn (array $v): bool => 'Éli Moreau' === $v['name']);
        self::assertNotNull($volunteer);
        self::assertIsString($volunteer['id']);
        $this->api->post('/api/volunteers/'.$volunteer['id'].'/accept', ['version' => $volunteer['version']]);
        self::assertStatus(200, $this->api);
        self::assertCount(0, $this->emails());
    }

    private function uploadCover(int $size): void
    {
        // Octets ajoutés après la fin de l'image : elle reste valide, seul son poids change.
        $file = UploadFixtures::fromBytes(str_pad(UploadFixtures::image('png', '32x32'), $size, "\0"));
        $this->api->as($this->account('GE'))->get('/api/events');
        $this->api->upload('/api/events/'.$this->memberId('slug', LiveEventFixtures::SLUG).'/files?purpose=event_cover', $file);
    }

    /**
     * Images limitées à 2 Mo en démonstration, 8 Mo ailleurs.
     */
    public function testImagesAreLimitedToTwoMegabytes(): void
    {
        $limit = 2 * 1024 * 1024;

        $this->uploadCover($limit);
        self::assertStatus(201, $this->api);
        $this->uploadCover($limit + 1);
        self::assertStatus(422, $this->api);
        self::assertStringContainsString('file.too_large', $this->api->content());

        $this->restart(false);
        $this->uploadCover($limit + 1);
        self::assertStatus(201, $this->api);
    }

    /**
     * DEMO-03 : un compte de démonstration n'est pas retiré par un autre des gestionnaires d'un évènement.
     */
    public function testDemoAccountsStayEventManagers(): void
    {
        $id = $this->api->dbString("SELECT m.id FROM event_manager m JOIN event e ON e.id = m.event_id JOIN app_user u ON u.id = m.user_id WHERE e.slug = :slug AND u.email = 'evenement@demo.invalid'", ['slug' => self::MAIN]);

        $this->api->as($this->account('AD'))->delete('/api/event-managers/'.$id);

        self::assertStatus(403, $this->api);
        self::assertSame('demo_locked', $this->api->code());
    }
}
