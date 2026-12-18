<?php

declare(strict_types=1);

namespace App\Account\Mail;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Liens vers le site de l'instance (SEC-28, SEC-13) : toujours construits depuis l'URL publique
 * configurée (`APP_PUBLIC_URL`), jamais depuis les en-têtes de la requête. Le jeton est porté dans
 * le **fragment** : il n'atteint ni les journaux du serveur ni l'en-tête `Referer`. La page
 * ouverte exige une action explicite (bouton) qui envoie le jeton à l'API dans le corps d'un `POST`.
 */
final readonly class SiteLinks
{
    public const string VERIFY_EMAIL = 'link/verify-email';
    public const string RESET_PASSWORD = 'link/reset-password';
    public const string ACCOUNT_INVITATION = 'link/account-invitation';
    public const string EMAIL_CHANGE = 'link/email-change';
    public const string EMAIL_CHANGE_CANCEL = 'link/email-change-cancel';
    public const string INVITATION = 'link/invitation';
    public const string UNSUBSCRIBE = 'link/unsubscribe';

    public function __construct(
        #[Autowire(env: 'APP_PUBLIC_URL')]
        private string $publicUrl,
    ) {
    }

    /**
     * @param string $path chemin du site sans langue ni barre initiale (`link/verify-email`)
     */
    public function page(string $locale, string $path, #[\SensitiveParameter] ?string $token = null): string
    {
        $url = rtrim($this->publicUrl, '/').'/'.rawurlencode($locale).'/'.ltrim($path, '/');

        return null === $token ? $url : $url.'#token='.rawurlencode($token);
    }

    public function host(): string
    {
        $host = parse_url($this->publicUrl, \PHP_URL_HOST);

        return \is_string($host) && '' !== $host ? $host : 'localhost';
    }
}
