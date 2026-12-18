<?php

declare(strict_types=1);

namespace App\Tests\Security\Review;

use App\Account\Session\Transport;
use App\Account\Token\AccountTokenManager;
use App\Account\Token\AccountTokenPurpose;
use App\Entity\User;
use App\Tests\Security\Tooling\ApiTestCase;
use App\Tests\Security\Tooling\ApiTester;
use App\Tests\Security\Tooling\RateLimits;
use App\Tests\Security\Tooling\Services;

/**
 * Revue de sécurité — comptes et authentification. Non-régression des défauts S-01 à S-12
 * (docs/reviews/security.md).
 */
final class AccountReviewTest extends ApiTestCase
{
    private const string ATTACKER_PASSWORD = 'Pir4te-Du-Dimanche-77';
    private const string VICTIM_PASSWORD = 'V1ctime-Tres-Prudente-31';

    /**
     * S-01 : une personne malveillante crée d'abord le compte de la victime ; la victime s'inscrit à son
     * tour et confirme son adresse : le mot de passe de la première ne doit pas ouvrir le compte.
     */
    public function testPreRegisteredPasswordDoesNotOpenTheAccountVerifiedByItsOwner(): void
    {
        $this->api->anonymous()->post('/api/auth/register', ['email' => 'victime@example.test', 'displayName' => 'Pirate', 'password' => self::ATTACKER_PASSWORD]);
        $this->api->post('/api/auth/register', ['email' => 'victime@example.test', 'displayName' => 'Victime', 'password' => self::VICTIM_PASSWORD]);
        $this->verify($this->tokenMailedTo('victime@example.test', 'link/verify-email'), self::VICTIM_PASSWORD);
        self::assertStatus(204, $this->api);

        $this->api->post('/api/auth/login', ['email' => 'victime@example.test', 'password' => self::ATTACKER_PASSWORD]);
        self::assertStatus(401, $this->api, 'Le mot de passe choisi par un tiers ouvre le compte de la victime.');
    }

    /**
     * S-01, l'autre ordre : la victime a commencé, un tiers s'inscrit après elle. Son propre lien reste
     * valable, et le lien du tiers, reçu par la victime, ne s'ouvre pas avec le mot de passe de celle-ci.
     */
    public function testALaterAttemptByAThirdPartyDoesNotReplaceTheOwners(): void
    {
        $this->register('Victime', self::VICTIM_PASSWORD);
        $own = $this->tokenMailedTo('victime@example.test', 'link/verify-email');
        $this->register('Pirate', self::ATTACKER_PASSWORD);
        $foreign = $this->tokenMailedTo('victime@example.test', 'link/verify-email');
        self::assertNotSame($own, $foreign);

        $this->verify($foreign, self::VICTIM_PASSWORD);
        self::assertStatus(401, $this->api);
        self::assertSame('invalid_credentials', $this->api->code());

        // Refusé sans perdre le lien : une faute de frappe se corrige.
        $this->verify($own, 'Pas-Le-Bon-Du-Tout-12');
        self::assertStatus(401, $this->api);
        $this->verify($own, self::VICTIM_PASSWORD);
        self::assertStatus(204, $this->api);

        $user = $this->api->em()->getRepository(User::class)->findOneBy(['email' => 'victime@example.test']);
        self::assertSame('Victime', $user?->getDisplayName());
        // L'adresse est prouvée : les autres tentatives n'existent plus.
        $this->verify($foreign, self::ATTACKER_PASSWORD);
        self::assertStatus(400, $this->api);
        self::assertSame(0, $this->api->dbInt("SELECT COUNT(*) FROM account_token WHERE purpose = 'verify_email'"));
        $this->login(self::ATTACKER_PASSWORD);
        self::assertStatus(401, $this->api);
        $this->login(self::VICTIM_PASSWORD);
        self::assertStatus(200, $this->api);
    }

    /** S-01 : un lien redemandé vaut pour chaque tentative ; le mot de passe désigne la bonne. */
    public function testAResentLinkFollowsThePasswordOfTheAttempt(): void
    {
        $this->register('Pirate', self::ATTACKER_PASSWORD);
        $this->register('Victime', self::VICTIM_PASSWORD);
        $this->api->post('/api/auth/resend-verification', ['email' => 'victime@example.test']);
        $this->verify($this->tokenMailedTo('victime@example.test', 'link/verify-email'), self::VICTIM_PASSWORD);
        self::assertStatus(204, $this->api);
        $this->login(self::ATTACKER_PASSWORD);
        self::assertStatus(401, $this->api);
        $this->login(self::VICTIM_PASSWORD);
        self::assertStatus(200, $this->api);
    }

    /** S-01 : le mot de passe d'un lien ne s'essaie pas plus librement qu'à la connexion. */
    public function testPasswordGuessesOnAVerificationLinkAreLimited(): void
    {
        RateLimits::enable(static::getContainer(), 'login_account_ip');
        $this->register('Victime', self::VICTIM_PASSWORD);
        $token = $this->tokenMailedTo('victime@example.test', 'link/verify-email');
        for ($i = 0; $i < RateLimits::limit('login_account_ip'); ++$i) {
            $this->verify($token, 'Essai-Numero-Plusieurs-'.$i);
        }
        $this->verify($token, self::VICTIM_PASSWORD);
        self::assertStatus(429, $this->api);
    }

    /** S-01 : s'inscrire puis se connecter ne dit pas si l'adresse avait déjà un compte. */
    public function testRegisteringThenLoggingInDoesNotRevealAnAccount(): void
    {
        $this->api->createUser('connue@example.test');
        $answers = [];
        foreach (['connue@example.test', 'libre@example.test'] as $email) {
            $this->api->anonymous()->post('/api/auth/register', ['email' => $email, 'displayName' => 'Curieuse', 'password' => self::ATTACKER_PASSWORD]);
            $this->api->post('/api/auth/login', ['email' => $email, 'password' => self::ATTACKER_PASSWORD]);
            $answers[] = [$this->api->client->getResponse()->getStatusCode(), $this->api->content()];
        }
        self::assertSame(401, $answers[0][0]);
        self::assertSame($answers[0], $answers[1]);
    }

    /**
     * Même défaut que S-01 : un compte jamais vérifié, créé par un tiers, ne prive pas l'adresse de son
     * invitation, et n'en garde rien une fois l'invitation acceptée.
     */
    public function testAnUnverifiedAccountDoesNotBlockAnInvitation(): void
    {
        $sa = $this->api->createUser('sa@example.test', [User::ROLE_SUPER_ADMIN], totp: true);
        $this->register('Pirate', self::ATTACKER_PASSWORD);
        $foreign = $this->tokenMailedTo('victime@example.test', 'link/verify-email');
        $this->api->as($sa)->post('/api/instance/users/invite', ['email' => 'victime@example.test', 'displayName' => 'Victime', 'role' => 'admin']);
        $this->api->anonymous()->post('/api/auth/accept-account-invitation', ['token' => $this->tokenMailedTo('victime@example.test', 'link/account-invitation'), 'password' => self::VICTIM_PASSWORD]);
        self::assertStatus(204, $this->api);
        $this->verify($foreign, self::ATTACKER_PASSWORD);
        self::assertStatus(400, $this->api);
        $this->login(self::ATTACKER_PASSWORD);
        self::assertStatus(401, $this->api);
        $this->login(self::VICTIM_PASSWORD);
        self::assertStatus(200, $this->api);
    }

    /** Même défaut que S-05 : l'invitation d'un compte tombe avec le rôle de qui l'a envoyée. */
    public function testAnAccountInvitationFallsWithItsSendersRole(): void
    {
        $sa = $this->api->createUser('sa@example.test', [User::ROLE_SUPER_ADMIN], totp: true);
        $this->api->as($sa)->post('/api/instance/users/invite', ['email' => 'victime@example.test', 'displayName' => 'Complice', 'role' => 'admin']);
        $token = $this->tokenMailedTo('victime@example.test', 'link/account-invitation');
        $this->api->em()->getConnection()->executeStatement("UPDATE app_user SET roles = '[]' WHERE id = :id", ['id' => $sa->getId()->toRfc4122()]);
        $this->api->em()->clear();
        $this->api->anonymous()->post('/api/auth/accept-account-invitation', ['token' => $token, 'password' => self::ATTACKER_PASSWORD]);
        self::assertStatus(400, $this->api);
        self::assertSame('invalid_token', $this->api->code());
    }

    private function register(string $name, string $password): void
    {
        $this->api->anonymous()->post('/api/auth/register', ['email' => 'victime@example.test', 'displayName' => $name, 'password' => $password]);
        self::assertStatus(202, $this->api);
    }

    private function verify(string $token, string $password): void
    {
        $this->api->anonymous()->post('/api/auth/verify-email', ['token' => $token, 'password' => $password]);
    }

    private function login(string $password): void
    {
        $this->api->anonymous()->post('/api/auth/login', ['email' => 'victime@example.test', 'password' => $password]);
    }

    /**
     * S-02 : la session volée change l'adresse, confirme, puis demande un second changement : le lien
     * d'annulation reçu par l'adresse d'origine (valable 7 jours, SEC-24) doit encore fonctionner.
     */
    public function testCancelLinkSurvivesASecondEmailChange(): void
    {
        $user = $this->api->createUser('ana@example.test');
        $this->api->as($user)->post('/api/me/change-email', ['email' => 'pirate@example.test']);
        $cancel = $this->tokenMailedTo('ana@example.test', 'link/email-change-cancel');
        $this->api->anonymous()->post('/api/auth/confirm-email-change', ['token' => $this->tokenMailedTo('pirate@example.test', 'link/email-change')]);
        self::assertStatus(204, $this->api);

        $user = $this->api->reload($user);
        self::assertSame('pirate@example.test', $user->getEmail());
        $this->api->as($user)->post('/api/me/change-email', ['email' => 'pirate2@example.test']);
        $this->api->anonymous()->post('/api/auth/cancel-email-change', ['token' => $cancel]);

        self::assertStatus(204, $this->api, 'Le lien d\'annulation du premier changement a été neutralisé.');
        self::assertSame('ana@example.test', $this->api->reload($user)->getEmail());
    }

    /**
     * S-02 : le lien d'annulation du second changement, reçu par la personne malveillante, ne lui rend
     * pas le compte ; la demande en cours et les sessions tombent aussi.
     */
    public function testCancellingRevokesLaterLinksAndSessions(): void
    {
        $user = $this->api->createUser('ana@example.test');
        $this->api->as($user)->post('/api/me/change-email', ['email' => 'pirate@example.test']);
        $cancel = $this->tokenMailedTo('ana@example.test', 'link/email-change-cancel');
        $this->api->anonymous()->post('/api/auth/confirm-email-change', ['token' => $this->tokenMailedTo('pirate@example.test', 'link/email-change')]);
        $this->api->as($this->api->reload($user))->post('/api/me/change-email', ['email' => 'pirate2@example.test']);
        $stolen = $this->api->token();
        $piratesCancel = $this->tokenMailedTo('pirate@example.test', 'link/email-change-cancel');
        $pending = $this->tokenMailedTo('pirate2@example.test', 'link/email-change');
        // Un compte jamais vérifié, créé à l'adresse quittée, n'empêche pas le retour.
        $this->api->anonymous()->post('/api/auth/register', ['email' => 'ana@example.test', 'displayName' => 'Pirate', 'password' => self::ATTACKER_PASSWORD]);

        $this->api->anonymous()->post('/api/auth/cancel-email-change', ['token' => $cancel]);
        self::assertStatus(204, $this->api);
        $this->api->post('/api/auth/cancel-email-change', ['token' => $piratesCancel]);
        self::assertStatus(400, $this->api);
        $this->api->post('/api/auth/confirm-email-change', ['token' => $pending]);
        self::assertStatus(400, $this->api);
        $this->api->withToken($stolen)->get('/api/me');
        self::assertStatus(401, $this->api);
        self::assertSame('ana@example.test', $this->api->reload($user)->getEmail());
    }

    /**
     * S-03 : inviter un compte avec le rôle AD donne un rôle global : SEC-24 exige la ré-authentification.
     */
    public function testInvitingAnAdministratorRequiresRecentAuthentication(): void
    {
        $sa = $this->api->createUser('sa@example.test', [User::ROLE_SUPER_ADMIN], totp: true);
        $this->api->as($sa, recentAuth: false)->post('/api/instance/users/invite', ['email' => 'futur-admin@example.test', 'displayName' => 'Futur admin', 'role' => 'admin']);

        self::assertStatus(403, $this->api, 'Don de rôle global accepté sans ré-authentification.');
        self::assertSame('reauthentication_required', $this->api->code());
    }

    /** Témoin de S-03 : l'autre façon de donner un rôle exige bien la ré-authentification. */
    public function testGrantingARoleRequiresRecentAuthentication(): void
    {
        $sa = $this->api->createUser('sa@example.test', [User::ROLE_SUPER_ADMIN], totp: true);
        $target = $this->api->createUser('cible@example.test');
        $this->api->as($sa, recentAuth: false)->post('/api/instance/users/'.$target->getId().'/grant-role', ['role' => 'admin']);

        self::assertStatus(403, $this->api);
        self::assertSame('reauthentication_required', $this->api->code());
    }

    /**
     * S-08 : un lien de réinitialisation envoyé à l'ancienne adresse ne vaut plus après le changement d'adresse.
     */
    public function testResetLinkSentToTheFormerAddressIsRevokedByTheEmailChange(): void
    {
        $user = $this->api->createUser('ancienne@example.test');
        $this->api->anonymous()->post('/api/auth/forgot-password', ['email' => 'ancienne@example.test']);
        $reset = $this->tokenMailedTo('ancienne@example.test', 'link/reset-password');
        $this->api->as($user)->post('/api/me/change-email', ['email' => 'neuve@example.test']);
        $this->api->anonymous()->post('/api/auth/confirm-email-change', ['token' => $this->tokenMailedTo('neuve@example.test', 'link/email-change')]);
        self::assertStatus(204, $this->api);

        $this->api->post('/api/auth/reset-password', ['token' => $reset, 'password' => self::ATTACKER_PASSWORD]);
        self::assertStatus(400, $this->api, 'Le lien envoyé à l\'ancienne adresse change encore le mot de passe.');
    }

    public function testMassAssignmentAtRegistrationAndProfileIsRefused(): void
    {
        foreach (['roles' => ['ROLE_SUPER_ADMIN'], 'verified' => true, 'demo' => true, 'id' => '01890000-0000-7000-8000-000000000000'] as $field => $value) {
            $this->api->anonymous()->post('/api/auth/register', ['email' => 'x@example.test', 'displayName' => 'X', 'password' => ApiTester::PASSWORD, $field => $value]);
            self::assertStatus(400, $this->api, $field);
            if ('id' !== $field) {
                self::assertSame('unknown_field', $this->api->code(), $field);
            }
        }
        self::assertSame(0, $this->api->em()->getRepository(User::class)->count(['email' => 'x@example.test']));
    }

    /** Un code TOTP accepté à la connexion ne sert ni à une seconde connexion ni à la ré-authentification. */
    public function testTotpCodeIsNotReplayedAcrossOperations(): void
    {
        $user = $this->api->createUser('totp@example.test', totp: true);
        $code = ApiTester::totpCode();
        $login = ['email' => 'totp@example.test', 'password' => ApiTester::PASSWORD, 'totpCode' => $code];
        $this->api->anonymous()->post('/api/auth/login', $login);
        self::assertStatus(200, $this->api);
        $this->api->anonymous()->post('/api/auth/login', $login);
        self::assertStatus(401, $this->api);

        $this->api->as($user, recentAuth: false)->post('/api/auth/reauthenticate', ['password' => ApiTester::PASSWORD, 'totpCode' => $code]);
        self::assertGreaterThanOrEqual(400, $this->api->client->getResponse()->getStatusCode());
    }

    /** Un jeton d'un usage n'est pas accepté pour un autre ; un jeton de session n'est pas un jeton de lien. */
    public function testAccountTokensAreBoundToTheirPurpose(): void
    {
        $user = $this->api->createUser('ana@example.test');
        $verify = Services::get(static::getContainer(), AccountTokenManager::class)->issue(AccountTokenPurpose::VerifyEmail, $user);
        $this->api->em()->flush();
        foreach ([$verify, $this->api->openSession($user)] as $token) {
            $this->api->anonymous()->post('/api/auth/reset-password', ['token' => $token, 'password' => self::ATTACKER_PASSWORD]);
            self::assertStatus(400, $this->api);
        }
    }

    /** Une session du site ne sert pas à l'application, et inversement (SEC-13). */
    public function testSessionIsBoundToItsTransport(): void
    {
        $user = $this->api->createUser('ana@example.test');
        $web = $this->api->openSession($user, Transport::Web);
        $app = $this->api->openSession($user);
        $this->api->withToken($web)->get('/api/me');
        self::assertStatus(401, $this->api);
        $this->api->withToken($app, Transport::Web)->get('/api/me');
        self::assertStatus(401, $this->api);
    }

    /** Un SA sans TOTP n'a aucune opération d'instance (SEC-26) et AD ne peut ni devenir SA ni toucher un SA. */
    public function testNoElevationToSuperAdministrator(): void
    {
        $bare = $this->api->createUser('sa-sans-totp@example.test', [User::ROLE_SUPER_ADMIN]);
        $sa = $this->api->createUser('sa@example.test', [User::ROLE_SUPER_ADMIN], totp: true);
        $admin = $this->api->createUser('ad@example.test', [User::ROLE_ADMIN], totp: true);
        foreach ([$bare, $admin] as $actor) {
            foreach (['grant-role' => ['role' => 'super_admin'], 'disable' => [], 'force-password-reset' => [], 'revoke-sessions' => []] as $action => $body) {
                $target = 'grant-role' === $action ? $actor : $sa;
                $this->api->as($actor)->post('/api/instance/users/'.$target->getId().'/'.$action, $body);
                self::assertContains($this->api->client->getResponse()->getStatusCode(), [403, 404], $action);
            }
        }
        self::assertFalse(\in_array(User::ROLE_SUPER_ADMIN, $this->api->reload($admin)->getRoles(), true));
    }
}
