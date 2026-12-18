<?php

declare(strict_types=1);

namespace App\Tests\Demo;

use App\DataFixtures\DemoAccounts;
use App\Domain\File\FileStorage;
use App\Security\Demo\DemoSchedule;
use App\Tests\Security\Tooling\ApiTester;
use App\Tests\Security\Tooling\Services;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Scheduler\Generator\MessageContext;

/**
 * DEMO-02, SEC-19 : réinitialisation de l'instance de démonstration.
 */
final class DemoResetTest extends DemoTestCase
{
    /**
     * État complet de la base, comparable d'un chargement à l'autre : chaque identifiant est remplacé
     * par son rang d'apparition (les relations restent donc vérifiées), le hachage salé est omis.
     *
     * @return array<string, string>
     */
    private function snapshot(): array
    {
        $connection = $this->api->em()->getConnection();
        $ranks = [];
        $state = [];
        foreach ($connection->fetchFirstColumn("SELECT table_name FROM information_schema.tables WHERE table_schema = current_schema() AND table_type = 'BASE TABLE' ORDER BY table_name") as $table) {
            self::assertIsString($table);
            $rows = [];
            foreach ($connection->fetchAllAssociative('SELECT * FROM '.$connection->quoteSingleIdentifier($table).' ORDER BY ctid') as $row) {
                unset($row['password']);
                $rows[] = json_encode($row, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE);
            }
            $state[$table] = (string) preg_replace_callback('/[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}/', static function (array $m) use (&$ranks): string {
                return '#'.($ranks[$m[0]] ??= \count($ranks));
            }, implode("\n", $rows));
        }

        return $state;
    }

    private function storage(): FileStorage
    {
        return Services::get(static::getContainer(), FileStorage::class);
    }

    public function testRefusedOutsideDemoMode(): void
    {
        $this->restart(false);
        $user = $this->api->createUser('vraie.personne@example.test');
        $file = $this->storage()->write('contenu');

        foreach ([[], ['--if-empty' => true], ['--reference-date' => '2027-03-20']] as $options) {
            $tester = $this->execute('app:demo:reset', $options);
            self::assertSame(1, $tester->getStatusCode());
            self::assertStringContainsString('APP_DEMO', $tester->getDisplay());
        }

        self::assertSame($user->getEmail(), $this->api->reload($user)->getEmail());
        self::assertTrue($this->storage()->exists($file));
        $this->storage()->delete($file);
    }

    /**
     * `APP_DEMO=1` posé par erreur sur la base d'une association : rien n'est effacé.
     */
    public function testRefusedOnADatabaseWithoutDemoAccounts(): void
    {
        $user = $this->api->createUser('tresoriere@association.test');

        $tester = $this->execute('app:demo:reset');

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('aucun compte de démonstration', (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
        self::assertSame($user->getEmail(), $this->api->reload($user)->getEmail());
    }

    public function testInvalidReferenceDateChangesNothing(): void
    {
        $this->resetDemo();
        $before = $this->snapshot();
        self::assertSame(1, $this->execute('app:demo:reset', ['--reference-date' => '20/03/2027'])->getStatusCode());
        self::assertSame($before, $this->snapshot());
    }

    /**
     * Deux réinitialisations donnent le même état, quoi qu'aient fait les visiteurs entre les deux.
     */
    public function testTwoResetsGiveTheSameState(): void
    {
        $this->resetDemo();
        $expected = $this->snapshot();
        self::assertStringContainsString('Halle aux blés', $expected['venue']);
        self::assertStringContainsString('Paola Participante', $expected['registration']);

        // Un visiteur s'en donne à cœur joie.
        $this->api->as($this->account('AD'))->post('/api/venues', ['name' => 'Repaire de vandales', 'address' => '1 rue Vide']);
        self::assertStatus(201, $this->api);
        $this->api->get('/api/venues');
        $this->api->upload('/api/venues/'.$this->memberId('name', 'Repaire de vandales').'/files');
        self::assertStatus(201, $this->api);
        $uploaded = $this->api->dbString("SELECT storage_name FROM stored_file f JOIN venue v ON v.id = f.venue_id WHERE v.name = 'Repaire de vandales'");
        self::assertTrue($this->storage()->exists($uploaded));
        $orphan = $this->storage()->write('fichier sans ligne en base');
        $this->api->anonymous()->post('/api/auth/login', ['email' => DemoAccounts::email('PA'), 'password' => DemoAccounts::PASSWORD]);
        $token = $this->api->string('token');
        self::assertNotSame($expected, $this->snapshot());

        $this->resetDemo();

        self::assertSame($expected, $this->snapshot());
        self::assertFalse($this->storage()->exists($uploaded));
        self::assertFalse($this->storage()->exists($orphan));
        // Chaque fichier attendu par la base est bien là.
        foreach ($this->api->em()->getConnection()->fetchFirstColumn('SELECT storage_name FROM stored_file') as $name) {
            self::assertIsString($name);
            self::assertTrue($this->storage()->exists($name));
        }
        // Les sessions ouvertes ne valent plus rien ; le compte se reconnecte.
        $this->api->withToken($token)->get('/api/me');
        self::assertStatus(401, $this->api);
        $this->api->anonymous()->post('/api/auth/login', ['email' => DemoAccounts::email('PA'), 'password' => DemoAccounts::PASSWORD]);
        self::assertStatus(200, $this->api);
    }

    public function testFirstStartLoadsTheDataOnlyOnce(): void
    {
        self::assertSame(0, $this->execute('app:demo:reset', ['--if-empty' => true])->getStatusCode());
        $this->account('GE');
        $this->api->createUser('invitee@demo.invalid');

        $tester = $this->execute('app:demo:reset', ['--if-empty' => true]);

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString('Données déjà présentes', $tester->getDisplay());
        self::assertSame(1, $this->api->dbInt("SELECT COUNT(*) FROM app_user WHERE email = 'invitee@demo.invalid'"));
    }

    /**
     * SEC-19 : aucun super-administrateur ne survit ni ne naît.
     */
    public function testNoSuperAdminAfterAReset(): void
    {
        $this->resetDemo();
        $this->api->createUser('intrus@demo.invalid', ['ROLE_SUPER_ADMIN']);
        $this->resetDemo();

        self::assertSame(0, $this->api->dbInt("SELECT COUNT(*) FROM app_user WHERE roles LIKE '%SUPER_ADMIN%'"));
        self::assertSame(\count(DemoAccounts::ACCOUNTS), $this->api->dbInt('SELECT COUNT(*) FROM app_user'));
        $this->api->anonymous()->post('/api/auth/login', ['email' => 'intrus@demo.invalid', 'password' => ApiTester::PASSWORD]);
        self::assertStatus(401, $this->api);
    }

    public function testPlannedEveryDayInDemoModeOnly(): void
    {
        $recurring = Services::get(static::getContainer(), DemoSchedule::class)->getSchedule()->getRecurringMessages();
        self::assertCount(1, $recurring);

        $now = new \DateTimeImmutable('2027-03-20T10:00:00+00:00');
        $trigger = $recurring[0]->getTrigger();
        $next = $trigger->getNextRunDate($now);
        self::assertNotNull($next);
        self::assertEquals(new \DateTimeImmutable('2027-03-21T04:00:00+00:00'), $next);
        self::assertEquals($next, DemoSchedule::nextReset($now));
        self::assertEquals(new \DateTimeImmutable('2027-03-22T04:00:00+00:00'), DemoSchedule::nextReset($next));

        $messages = [...$recurring[0]->getMessages(new MessageContext('demo', 'x', $trigger, $next))];
        self::assertInstanceOf(RunCommandMessage::class, $messages[0] ?? null);
        self::assertSame('app:demo:reset --no-interaction', $messages[0]->input);

        $this->restart(false);
        self::assertSame([], Services::get(static::getContainer(), DemoSchedule::class)->getSchedule()->getRecurringMessages());
    }
}
