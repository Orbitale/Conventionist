<?php

declare(strict_types=1);

namespace App\Tests\Security\Review;

use App\Account\Session\Transport;
use App\Command\CheckDeploymentCommand;
use App\Tests\Security\Matrix\Actor;
use App\Tests\Security\Tooling\RateLimits;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Revue de sécurité — données conservées, entrées, sorties, débit. Non-régression des défauts (docs/reviews/security.md).
 */
final class OutputReviewTest extends ReviewTestCase
{
    /**
     * S-07 : EVT-13, l'anonymisation ne laisse aucune donnée personnelle des inscrits et bénévoles.
     */
    public function testAnonymizationLeavesNoPersonalData(): void
    {
        $event = $this->id('eventA');
        $this->sql("UPDATE event SET starts_at = '2027-03-10 10:00:00+00', ends_at = '2027-03-12 10:00:00+00' WHERE id = :id", ['id' => $event]);
        $this->sql("UPDATE registration_block SET email_canonical = 'bloque@matrix.test' WHERE id = :id", ['id' => $this->id('registrationBlockA')]);
        // Textes libres qui peuvent nommer quelqu'un.
        $sessions = 'session_id IN (SELECT id FROM session WHERE event_id = :id)';
        $texts = [
            'session_cancellation_request' => [['reason', 'decision_message'], $sessions],
            'volunteer_request' => [['instructions', 'decision_message'], $sessions],
            'proposal' => [['message', 'organizer_message'], 'event_id = :id'],
        ];
        foreach ($texts as $table => [[$first, $second], $where]) {
            $this->sql(\sprintf("UPDATE %s SET %s = 'Appeler Mme Untel', %s = 'Appeler Mme Untel' WHERE %s", $table, $first, $second, $where), ['id' => $event]);
        }
        $version = $this->api->dbInt('SELECT version FROM event WHERE id = :id', ['id' => $event]);
        $this->actor(Actor::GE)->post('/api/events/'.$event.'/anonymize', ['version' => $version, 'confirm' => true]);
        self::assertStatus(200, $this->api);

        $connection = $this->api->em()->getConnection();
        $left = [];
        foreach ($connection->fetchAllKeyValue("SELECT table_name || '.' || column_name, 1 FROM information_schema.columns WHERE table_schema = current_schema() AND data_type IN ('character varying', 'text', 'json', 'jsonb')") as $column => $ignored) {
            [$table, $name] = explode('.', (string) $column);
            if ('app_user' === $table) {
                continue;
            }
            foreach (['link-valid@matrix.test', 'pending@matrix.test', 'bloque@matrix.test'] as $needle) {
                $count = $connection->fetchOne(\sprintf('SELECT COUNT(*) FROM "%s" WHERE "%s"::text LIKE :needle', $table, $name), ['needle' => '%'.$needle.'%']);
                if (0 !== $count) {
                    $left[] = $table.'.'.$name.' : '.$needle;
                }
            }
        }
        self::assertSame(0, $this->api->dbInt('SELECT COUNT(*) FROM volunteer WHERE event_id = :id AND (phone IS NOT NULL OR email_canonical IS NOT NULL OR internal_notes IS NOT NULL)', ['id' => $event]));
        self::assertSame([], $left);
        self::assertSame(0, $this->api->dbInt('SELECT COUNT(*) FROM registration_block WHERE event_id = :id', ['id' => $event]));
        foreach ($texts as $table => [[$first, $second], $where]) {
            self::assertGreaterThan(0, $this->api->dbInt(\sprintf('SELECT COUNT(*) FROM %s WHERE %s', $table, $where), ['id' => $event]), 'témoin : '.$table);
            self::assertSame(0, $this->api->dbInt(\sprintf('SELECT COUNT(*) FROM %s WHERE %s AND (%s IS NOT NULL OR %s IS NOT NULL)', $table, $where, $first, $second), ['id' => $event]), $table);
        }
    }

    /**
     * S-11 : un compte de démonstration (mot de passe public) laissé dans une instance réelle bloque le
     * déploiement. La connexion, elle, n'est pas concernée.
     */
    public function testDemoAccountsOutsideTheDemoModeFailTheDeploymentCheck(): void
    {
        self::assertFalse($this->deploymentRefusesDemoAccounts(false));
        $this->api->createUser('gestionnaire@demo.invalid', demo: true);
        self::assertTrue($this->deploymentRefusesDemoAccounts(false));
        self::assertFalse($this->deploymentRefusesDemoAccounts(true));
    }

    private function deploymentRefusesDemoAccounts(bool $demoMode): bool
    {
        $command = new CheckDeploymentCommand('prod', false, '', '', 'https://asso.test', '', '^asso\.test$', '', $demoMode, 'null://null', connection: $this->api->em()->getConnection());

        return array_any($command->collectFailures(), static fn (string $failure): bool => str_contains($failure, 'compte(s) de démonstration'));
    }

    #[DataProvider('scripts')]
    public function testRichTextIsSanitizedOnWrite(string $html): void
    {
        $this->actor(Actor::AN)->post('/api/activities', ['name' => 'Atelier', 'type' => 'workshop', 'description' => $html]);
        self::assertStatus(201, $this->api);
        $stored = strtolower($this->api->dbString("SELECT COALESCE(description, '') FROM activity WHERE id = :id", ['id' => $this->api->string('id')]));
        self::assertDoesNotMatchRegularExpression('/<(?!\/?(p|br|strong|em|ul|ol|li|a)\b)[a-z!\/]/', $stored);
        self::assertDoesNotMatchRegularExpression('/<[^>]*\s(on\w+|style|srcset|src|class|id)\s*=/', $stored);
        self::assertDoesNotMatchRegularExpression('/href\s*=\s*"(?!https:|mailto:)/', $stored);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function scripts(): iterable
    {
        yield 'script' => ['<p>a<script>alert(1)</script></p>'];
        yield 'attribut' => ['<p onclick="alert(1)" style="x:expression(1)" class=a>a</p><img src=x onerror=alert(1)>'];
        yield 'lien javascript' => ['<a href="java&#x73;cript:alert(1)">a</a><a href=" JaVaScRiPt:alert(1)">b</a><a href="data:text/html,x">c</a><a href="//evil.example">d</a>'];
        yield 'svg et math' => ['<svg><g/onload=alert(1)></svg><math><mtext></p><style><a title="</style><img src onerror=alert(1)>">'];
        yield 'commentaire' => ['<!--><img src=x onerror=alert(1)>--><template><script>1</script></template>'];
        yield 'mal fermé' => ['<p><a href="https://ok.example" "onmouseover=alert(1)" x>t'];
    }

    /** Une formule saisie par un anonyme est neutralisée dans l'export du gestionnaire. */
    public function testFormulasAreNeutralizedInTheRegistrationExport(): void
    {
        foreach (['=1+1', '+1', '-1', '@SUM(A1)', '=HYPERLINK("x","y")'] as $index => $name) {
            $this->sql('UPDATE registration SET name = :name WHERE id = :id', ['name' => $name, 'id' => $this->id('registrationA')]);
            $this->actor(Actor::GE)->download('/api/events/'.$this->id('eventA').'/exports/registrations');
            self::assertStatus(200, $this->api, (string) $index);
            foreach (explode("\r\n", ltrim($this->rawBody(), "\u{FEFF}")) as $line) {
                foreach (str_getcsv($line, ',', '"', '') as $cell) {
                    self::assertDoesNotMatchRegularExpression('/^[=+@\t\r-]/', (string) $cell);
                }
            }
        }
    }

    /** Aucun en-tête CORS pour une origine inconnue, ni reflet, ni `null`. */
    public function testCorsNeverReflectsAnUnknownOrigin(): void
    {
        foreach (['https://evil.example', 'null', 'http://localhost.evil.example', 'http://localhost:1'] as $origin) {
            $this->api->withToken($this->world->token(Actor::GE, Transport::Web), Transport::Web)->get('/api/me', ['Origin' => $origin]);
            self::assertNotSame($origin, $this->api->client->getResponse()->headers->get('Access-Control-Allow-Origin'));
            $this->api->anonymous()->request('OPTIONS', '/api/me', null, ['Origin' => $origin, 'Access-Control-Request-Method' => 'POST']);
            self::assertNotSame($origin, $this->api->client->getResponse()->headers->get('Access-Control-Allow-Origin'));
        }
    }

    /** Sauts de ligne et en-têtes d'e-mail : refusés dans tout nom ou adresse envoyé par un anonyme. */
    public function testEmailHeaderInjectionIsRefused(): void
    {
        $path = '/api/public/sessions/'.$this->id('sessionA').'/registrations';
        $mails = \count($this->emails());
        foreach ([['name' => "X\r\nBcc: a@evil.example", 'email' => 'v@example.test'], ['name' => 'X', 'email' => "v@example.test\r\nBcc: a@evil.example"], ['name' => 'X', 'email' => 'v@example.test,a@evil.example'], ['name' => 'X', 'email' => '"a@evil.example" <v@example.test>']] as $body) {
            $this->api->anonymous()->post($path, $body + ['partySize' => 1]);
            self::assertStatus(422, $this->api);
        }
        self::assertCount($mails, $this->emails());
    }

    /** Le débit d'envoi de fichier est borné par compte, et pas seulement par lieu ou évènement. */
    public function testFileUploadsAreLimitedPerAccount(): void
    {
        RateLimits::enable(static::getContainer(), 'file_upload_account');
        $limit = RateLimits::limit('file_upload_account');
        $path = '/api/events/'.$this->id('eventA').'/files?purpose=event_cover';
        for ($i = 0; $i < $limit; ++$i) {
            $this->actor(Actor::GE)->upload($path, 'text:pas une image');
            self::assertStatus(422, $this->api);
        }
        $this->actor(Actor::GE)->upload($path, 'text:pas une image');
        self::assertStatus(429, $this->api);
        // Un refus d'accès ne consomme pas le débit d'autrui et ne révèle rien.
        $this->actor(Actor::USER)->upload($path);
        self::assertStatus(404, $this->api);
    }

    /** L'adresse cliente vient de la connexion : un en-tête `X-Forwarded-For` ne remet aucun compteur à zéro. */
    public function testSpoofedForwardedAddressDoesNotResetTheLimits(): void
    {
        RateLimits::enable(static::getContainer(), 'public_form_ip');
        $this->api->client->setServerParameters(['REMOTE_ADDR' => '203.0.113.9']);
        $statuses = [];
        for ($i = 0; $i <= RateLimits::limit('public_form_ip'); ++$i) {
            $this->api->anonymous()->post('/api/auth/forgot-password', ['email' => "x$i@example.test"], ['X-Forwarded-For' => "198.51.100.$i", 'Forwarded' => "for=198.51.100.$i", 'X-Real-IP' => "198.51.100.$i"]);
            $statuses[] = $this->httpStatus();
        }
        self::assertSame(429, array_last($statuses));
    }

    /** Un responsable n'accepte ni ne refuse le souhait d'un bénévole d'une autre équipe ou d'un autre évènement. */
    public function testTeamLeadCannotDecideForeignWishes(): void
    {
        foreach (['wishA2', 'wishB'] as $wish) {
            foreach (['decline' => [], 'accept' => ['mode' => 'existing', 'shiftId' => $this->id('shiftFreeA')]] as $action => $body) {
                $this->actor(Actor::RE)->post('/api/shift-wishes/'.$this->id($wish).'/'.$action, $body);
                self::assertStatus(404, $this->api, $wish.' '.$action);
            }
        }
    }
}
