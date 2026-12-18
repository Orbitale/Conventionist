<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Command\CheckDeploymentCommand;
use App\Command\CheckDeploymentPublicSuffixes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * SEC-30 : chaque condition de `app:check-deployment` a son test (SEC-27 compris).
 */
final class CheckDeploymentCommandTest extends TestCase
{
    public function testAValidConfigurationPasses(): void
    {
        self::assertSame([], self::command()->collectFailures());
    }

    public function testASeparateApiOriginOnHttpsPasses(): void
    {
        $command = self::command(apiPublicUrl: 'https://api.asso.test', corsAllowOrigin: 'https://asso.test');

        self::assertSame([], $command->collectFailures());
    }

    /**
     * SEC-27 : site et API sous un même domaine enregistrable.
     */
    #[DataProvider('provideSeparateOriginsThatShareARegistrableDomain')]
    public function testSeparateOriginsUnderTheSameRegistrableDomainPass(string $site, string $api): void
    {
        self::assertSame([], self::command(publicUrl: $site, apiPublicUrl: $api, corsAllowOrigin: strtolower($site))->collectFailures());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideSeparateOriginsThatShareARegistrableDomain(): iterable
    {
        yield 'sous-domaine api' => ['https://asso.example.org', 'https://api.asso.example.org'];
        yield 'deux sous-domaines' => ['https://www.ludophiles.fr', 'https://api.ludophiles.fr'];
        yield 'suffixe à deux niveaux' => ['https://www.asso.co.uk', 'https://api.asso.co.uk'];
        yield 'même hôte, autre port' => ['https://ludophiles.fr', 'https://ludophiles.fr:8443'];
        yield 'casse différente' => ['https://Ludophiles.FR', 'https://API.ludophiles.fr'];
    }

    #[DataProvider('provideSeparateOriginsWithoutACommonRegistrableDomain')]
    public function testSeparateOriginsWithoutACommonRegistrableDomainAreRejected(string $site, string $api, string $expected): void
    {
        $failures = self::command(publicUrl: $site, apiPublicUrl: $api, corsAllowOrigin: $site)->collectFailures();

        self::assertCount(1, $failures, implode("\n", $failures));
        self::assertStringContainsString($expected, $failures[0]);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function provideSeparateOriginsWithoutACommonRegistrableDomain(): iterable
    {
        yield 'deux domaines' => ['https://asso.fr', 'https://api.autre.fr', 'même domaine enregistrable'];
        yield 'même suffixe de registre seulement' => ['https://asso.co.uk', 'https://autre.co.uk', 'même domaine enregistrable'];
        yield 'GitHub Pages' => ['https://asso.github.io', 'https://asso-api.github.io', 'suffixe public mutualisé'];
        yield 'Netlify' => ['https://asso.netlify.app', 'https://asso-api.netlify.app', 'suffixe public mutualisé'];
        yield 'site mutualisé, API ailleurs' => ['https://asso.github.io', 'https://api.asso.fr', 'même domaine enregistrable'];
        yield 'API sur une adresse IP' => ['https://asso.fr', 'https://203.0.113.10', 'même domaine enregistrable'];
        yield 'API sur le suffixe lui-même' => ['https://asso.github.io', 'https://github.io', 'suffixe public mutualisé'];
    }

    public function testASingleOriginOnASharedSuffixIsNotConcerned(): void
    {
        // Origine unique : le cookie `__Host-` est lié à l'hôte exact, SEC-27 ne vise que la variante séparée.
        self::assertSame([], self::command(publicUrl: 'https://asso.github.io')->collectFailures());
        self::assertSame([], self::command(publicUrl: 'https://asso.github.io', apiPublicUrl: 'https://asso.github.io')->collectFailures());
    }

    public function testRegistrableDomains(): void
    {
        $suffixes = new CheckDeploymentPublicSuffixes();

        self::assertSame('example.org', $suffixes->registrableDomain('a.b.example.org'));
        self::assertSame('asso.co.uk', $suffixes->registrableDomain('www.asso.co.uk'));
        self::assertSame('asso.github.io', $suffixes->registrableDomain('asso.github.io'));
        self::assertSame('github.io', $suffixes->registrableDomain('asso.github.io', false));
        self::assertNull($suffixes->registrableDomain('github.io'));
        self::assertNull($suffixes->registrableDomain('co.uk'));
        self::assertNull($suffixes->registrableDomain('localhost'));
        self::assertNull($suffixes->registrableDomain('192.0.2.1'));
        // Règles à joker et exceptions de la liste.
        self::assertNull($suffixes->registrableDomain('anything.ck'));
        self::assertSame('www.ck', $suffixes->registrableDomain('www.ck'));
        self::assertSame('asso.anything.ck', $suffixes->registrableDomain('x.asso.anything.ck'));
    }

    #[DataProvider('provideUnsafeConfigurations')]
    public function testAnUnsafeConfigurationIsRejected(CheckDeploymentCommand $command, string $expected): void
    {
        $failures = $command->collectFailures();

        self::assertCount(1, $failures, implode("\n", $failures));
        self::assertStringContainsString($expected, $failures[0]);
    }

    /**
     * @return iterable<string, array{CheckDeploymentCommand, string}>
     */
    public static function provideUnsafeConfigurations(): iterable
    {
        yield 'debug actif' => [self::command(debug: true), 'sans debug'];
        yield 'environnement de développement' => [self::command(environment: 'dev'), '« prod »'];
        yield 'secret trop court' => [self::command(appSecret: 'trop-court'), 'APP_SECRET doit faire au moins 32 octets'];
        yield 'mot de passe de base trop court' => [self::command(databaseUrl: 'postgresql://app:Zr8kq2Lw0pVx7TnB@database:5432/app'), 'mot de passe de DATABASE_URL doit faire au moins 32 octets'];
        yield 'secret d\'exemple du dépôt' => [self::command(appSecret: 'EXEMPLE-secret-de-developpement-a-ne-jamais-utiliser'), 'APP_SECRET contient une valeur d\'exemple'];
        yield 'mot de passe de base d\'exemple' => [self::command(databaseUrl: 'postgresql://app:EXEMPLE-mot-de-passe-de-developpement-public@database:5432/app'), 'DATABASE_URL contient une valeur d\'exemple'];
        yield 'identifiants d\'envoi d\'exemple' => [self::command(mailerDsn: 'smtp://EXEMPLE-utilisateur:EXEMPLE-mot-de-passe@smtp.example.org:587'), 'MAILER_DSN contient une valeur d\'exemple'];
        yield 'site en http' => [self::command(publicUrl: 'http://asso.test'), 'APP_PUBLIC_URL'];
        yield 'API en http' => [self::command(apiPublicUrl: 'http://api.asso.test'), 'APP_API_PUBLIC_URL'];
        yield 'hôtes de confiance vides' => [self::command(trustedHosts: ' '), 'TRUSTED_HOSTS'];
        yield 'tout hôte de confiance' => [self::command(trustedHosts: '.*'), 'TRUSTED_HOSTS'];
        yield 'tout hôte de confiance, ancré' => [self::command(trustedHosts: '^.+$'), 'TRUSTED_HOSTS'];
        yield 'un motif trop large parmi deux' => [self::command(trustedHosts: '^asso\.test$, ^.*$'), 'TRUSTED_HOSTS'];
        yield 'hôte de confiance sans fin' => [self::command(trustedHosts: '^asso\.test'), 'TRUSTED_HOSTS'];
        yield 'hôte de confiance sans début' => [self::command(trustedHosts: 'asso\.test$'), 'TRUSTED_HOSTS'];
        yield 'motif d\'hôte invalide' => [self::command(trustedHosts: '^(asso'), 'TRUSTED_HOSTS'];
        yield 'origine CORS en motif' => [self::command(corsAllowOrigin: 'https://*.asso.test'), 'origine https exacte'];
        yield 'origine CORS localhost' => [self::command(corsAllowOrigin: 'https://localhost:5173'), 'localhost'];
        yield 'origine CORS Tauri' => [self::command(corsAllowOrigin: 'tauri://localhost'), 'origine https exacte'];
        yield 'origine CORS Tauri (Android)' => [self::command(corsAllowOrigin: 'https://tauri.localhost'), 'origine Tauri'];
        yield 'démonstration avec envoi réel' => [self::command(demo: true), 'null://null'];
    }

    /**
     * Les motifs légitimes ne sont pas pris pour trop larges.
     */
    #[DataProvider('provideStrictTrustedHosts')]
    public function testStrictTrustedHostsPass(string $publicUrl, string $trustedHosts): void
    {
        self::assertSame([], self::command(publicUrl: $publicUrl, trustedHosts: $trustedHosts)->collectFailures());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideStrictTrustedHosts(): iterable
    {
        yield 'deux hôtes' => ['https://asso.test', '^asso\.test$,^www\.asso\.test$'];
        yield 'alternative' => ['https://asso.test', '^(www\.|api\.)?asso\.test$'];
        yield 'tous ses sous-domaines' => ['https://www.asso.test', '^.+\.asso\.test$'];
    }

    public function testDemonstrationWithoutRealMailPasses(): void
    {
        self::assertSame([], self::command(demo: true, mailerDsn: 'null://null')->collectFailures());
    }

    /**
     * Configuration valide, dont chaque test ne change qu'un paramètre.
     */
    private static function command(
        string $environment = 'prod',
        bool $debug = false,
        string $appSecret = 'b7Qd0mVn3xT8sKpLr2Yw9ZcHf6Ja1Ue4GiNo5XvB',
        string $databaseUrl = 'postgresql://app:Zr8kq2Lw0pVx7TnBh4Jc6Yd1Ms9Fg3Qe5Ua@database:5432/app?serverVersion=17',
        string $publicUrl = 'https://asso.test',
        string $apiPublicUrl = '',
        string $trustedHosts = '^asso\.test$',
        string $corsAllowOrigin = '',
        bool $demo = false,
        string $mailerDsn = 'smtp://user:pass@smtp.asso.test:587',
    ): CheckDeploymentCommand {
        return new CheckDeploymentCommand($environment, $debug, $appSecret, $databaseUrl, $publicUrl, $apiPublicUrl, $trustedHosts, $corsAllowOrigin, $demo, $mailerDsn);
    }
}
