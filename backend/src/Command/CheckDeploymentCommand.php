<?php

declare(strict_types=1);

namespace App\Command;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DBALException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * SEC-30 : vérification du déploiement, bloquante au démarrage du conteneur de production
 * (docker/php/entrypoint.sh) et lancée par `make check-deploy`. Seul endroit du code qui porte
 * ces vérifications.
 *
 * Conditions : environnement « prod » sans debug ; secrets ni d'exemple ni trop courts ; URL
 * publiques en https ; hôtes de confiance renseignés et limités aux siens ; origine autorisée exacte (ni motif, ni
 * localhost, ni Tauri) ; démonstration sans envoi d'e-mail réel ; hors démonstration, aucun compte de
 * démonstration dans la base (leur mot de passe est public) ; et, si le site et l'API ont deux
 * hôtes différents, même domaine enregistrable, hors suffixe public mutualisé (SEC-27).
 */
#[AsCommand(
    name: 'app:check-deployment',
    description: 'Vérifie que la configuration de l\'instance est sûre pour la production (SEC-30).',
)]
final readonly class CheckDeploymentCommand
{
    /** Marqueurs des valeurs d'exemple versionnées dans le dépôt (.env, compose.yaml, .env.prod.example). */
    private const array EXAMPLE_MARKERS = ['EXEMPLE', 'ChangeMe', 'changeme', 'example'];
    private const int MIN_SECRET_BYTES = 32;

    public function __construct(
        #[Autowire(param: 'kernel.environment')]
        private string $environment,
        #[Autowire(param: 'kernel.debug')]
        private bool $debug,
        #[Autowire(env: 'APP_SECRET')]
        private string $appSecret,
        #[Autowire(env: 'DATABASE_URL')]
        private string $databaseUrl,
        #[Autowire(env: 'APP_PUBLIC_URL')]
        private string $publicUrl,
        #[Autowire(env: 'APP_API_PUBLIC_URL')]
        private string $apiPublicUrl,
        #[Autowire(env: 'TRUSTED_HOSTS')]
        private string $trustedHosts,
        #[Autowire(env: 'CORS_ALLOW_ORIGIN')]
        private string $corsAllowOrigin,
        #[Autowire(env: 'bool:APP_DEMO')]
        private bool $demo,
        #[Autowire(env: 'MAILER_DSN')]
        private string $mailerDsn,
        private CheckDeploymentPublicSuffixes $publicSuffixes = new CheckDeploymentPublicSuffixes(),
        private ?Connection $connection = null,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $failures = $this->collectFailures();

        if ([] !== $failures) {
            $io->error(array_merge(['Déploiement refusé (SEC-30) :'], $failures));

            return Command::FAILURE;
        }

        $io->success('Configuration de déploiement valide.');

        return Command::SUCCESS;
    }

    /**
     * @return list<string> une ligne par condition non remplie ; vide si tout est correct
     */
    public function collectFailures(): array
    {
        $failures = [];

        if ('prod' !== $this->environment || $this->debug) {
            $failures[] = \sprintf('L\'application doit tourner en environnement « prod » sans debug (APP_ENV=%s, debug=%s).', $this->environment, $this->debug ? 'oui' : 'non');
        }

        $databasePassword = rawurldecode((string) parse_url($this->databaseUrl, \PHP_URL_PASS));
        foreach (['APP_SECRET' => $this->appSecret, 'Le mot de passe de DATABASE_URL' => $databasePassword] as $name => $secret) {
            if (\strlen($secret) < self::MIN_SECRET_BYTES) {
                $failures[] = \sprintf('%s doit faire au moins %d octets.', $name, self::MIN_SECRET_BYTES);
            }
        }

        foreach (['APP_SECRET' => $this->appSecret, 'DATABASE_URL' => $this->databaseUrl, 'MAILER_DSN' => $this->mailerDsn] as $name => $value) {
            if ($this->looksLikeExample($value)) {
                $failures[] = \sprintf('%s contient une valeur d\'exemple du dépôt.', $name);
            }
        }

        if (!$this->isHttps($this->publicUrl)) {
            $failures[] = 'APP_PUBLIC_URL doit être une URL https.';
        }
        if ('' !== $this->apiPublicUrl && !$this->isHttps($this->apiPublicUrl)) {
            $failures[] = 'APP_API_PUBLIC_URL doit être une URL https (ou vide pour la même origine).';
        }

        if ('' === trim($this->trustedHosts)) {
            $failures[] = 'TRUSTED_HOSTS ne doit pas être vide.';
        } elseif ($this->trustsForeignHosts()) {
            $failures[] = 'TRUSTED_HOSTS accepte des hôtes qui ne sont pas les vôtres (ou n\'est pas une expression régulière valide) : écrivez le motif en entier, par exemple ^asso\.fr$.';
        }

        if ('' !== $this->corsAllowOrigin) {
            if (1 !== preg_match('#^https://[a-z0-9.-]+(:\d+)?$#', $this->corsAllowOrigin)) {
                $failures[] = 'CORS_ALLOW_ORIGIN doit être une origine https exacte, sans motif ni origine Tauri.';
            } elseif (1 === preg_match('#^https://(localhost|127\.0\.0\.1|tauri\.localhost)(:|$)#', $this->corsAllowOrigin)) {
                $failures[] = 'CORS_ALLOW_ORIGIN ne doit désigner ni localhost ni une origine Tauri.';
            }
        }

        if ($this->demo && !str_starts_with($this->mailerDsn, 'null://')) {
            $failures[] = 'Le mode démonstration (APP_DEMO=1) exige MAILER_DSN=null://null : aucun e-mail réel.';
        }

        $demoAccounts = $this->demo ? 0 : $this->countDemoAccounts();
        if ($demoAccounts > 0) {
            $failures[] = \sprintf('La base contient %d compte(s) de démonstration, au mot de passe public, alors que APP_DEMO=0 : repartez d\'une base vide ou supprimez-les.', $demoAccounts);
        }

        $domainFailure = $this->registrableDomainFailure();
        if (null !== $domainFailure) {
            $failures[] = $domainFailure;
        }

        return $failures;
    }

    /**
     * SEC-27 : en variante séparée, le site et l'API partagent le même domaine enregistrable, qui
     * n'est pas un suffixe public mutualisé (`*.github.io`, `*.netlify.app`…) : sans cela le cookie
     * de session, `SameSite=Lax`, ne protège plus des autres sites du même suffixe.
     */
    private function registrableDomainFailure(): ?string
    {
        $site = parse_url($this->publicUrl, \PHP_URL_HOST);
        $api = '' === $this->apiPublicUrl ? null : parse_url($this->apiPublicUrl, \PHP_URL_HOST);
        if (!\is_string($site) || !\is_string($api) || strtolower($site) === strtolower($api)) {
            return null;
        }

        $siteDomain = $this->publicSuffixes->registrableDomain($site);
        $apiDomain = $this->publicSuffixes->registrableDomain($api);
        if (null !== $siteDomain && $siteDomain === $apiDomain) {
            return null;
        }

        $shared = $this->publicSuffixes->registrableDomain($site, false);
        if (null !== $shared && $shared === $this->publicSuffixes->registrableDomain($api, false)) {
            return \sprintf('Le site (%s) et l\'API (%s) ne partagent que « %s », un suffixe public mutualisé : ils doivent être sous un même domaine enregistrable qui vous appartient (SEC-27).', $site, $api, $shared);
        }

        return \sprintf('Le site (%s) et l\'API (%s) doivent partager le même domaine enregistrable (SEC-27).', $site, $api);
    }

    /**
     * Même lecture que Symfony : motifs séparés par des virgules, non ancrés d'office. Les sondes sont
     * des hôtes que n'importe qui peut avoir : étranger, le vôtre en préfixe, le vôtre en suffixe.
     */
    private function trustsForeignHosts(): bool
    {
        $site = parse_url($this->publicUrl, \PHP_URL_HOST);
        $probes = ['attaquant.invalid', '203.0.113.66'];
        if (\is_string($site)) {
            $probes[] = $site.'.attaquant.invalid';
            $domain = $this->publicSuffixes->registrableDomain($site);
            if (null !== $domain) {
                $probes[] = 'attaquant'.$domain;
            }
        }
        foreach (preg_split('/\s*+,\s*+(?![^{]*})/', trim($this->trustedHosts)) ?: [] as $pattern) {
            foreach ($probes as $probe) {
                // `false` : motif invalide.
                if (0 !== @preg_match('{'.$pattern.'}i', $probe)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Base pas encore créée ou injoignable : il n'y a rien à refuser, le démarrage s'en charge.
     */
    private function countDemoAccounts(): int
    {
        try {
            $count = $this->connection?->fetchOne('SELECT COUNT(*) FROM app_user WHERE demo = true');
        } catch (DBALException) {
            return 0;
        }

        return is_numeric($count) ? (int) $count : 0;
    }

    private function looksLikeExample(string $value): bool
    {
        return array_any(self::EXAMPLE_MARKERS, static fn (string $marker): bool => str_contains($value, $marker));
    }

    private function isHttps(string $url): bool
    {
        return 'https' === parse_url($url, \PHP_URL_SCHEME) && \is_string(parse_url($url, \PHP_URL_HOST));
    }
}
