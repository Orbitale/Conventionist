<?php

declare(strict_types=1);

namespace App\Security\RateLimit;

use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Accès par leur nom aux limiteurs de `config/packages/rate_limiter.yaml` (configuration unique de
 * SECURITY annexe A).
 *
 * En environnement de test, les limiteurs sont déclarés « sans limite » ; les tests de limitation
 * réactivent un limiteur avec ses valeurs de production par `replace()` (voir
 * `App\Tests\Security\Tooling\RateLimits`).
 */
#[Autoconfigure(public: true)]
final class RateLimiterRegistry
{
    public const array NAMES = [
        'login_account_ip', 'login_ip', 'public_form_ip', 'invitation_account',
        'unverified_email_hourly', 'unverified_email_daily', 'unverified_email_instance',
        'manage_link_resend', 'invalid_link_token_ip', 'pdf_account', 'export_account',
        'csv_import_account', 'data_download_account', 'email_change_account', 'file_upload_account',
        'manager_digest_event',
    ];

    /** @var array<string, RateLimiterFactoryInterface> */
    private array $replacements = [];

    public function __construct(
        #[AutowireLocator([
            'login_account_ip' => new Autowire(service: 'limiter.login_account_ip'),
            'login_ip' => new Autowire(service: 'limiter.login_ip'),
            'public_form_ip' => new Autowire(service: 'limiter.public_form_ip'),
            'invitation_account' => new Autowire(service: 'limiter.invitation_account'),
            'unverified_email_hourly' => new Autowire(service: 'limiter.unverified_email_hourly'),
            'unverified_email_daily' => new Autowire(service: 'limiter.unverified_email_daily'),
            'unverified_email_instance' => new Autowire(service: 'limiter.unverified_email_instance'),
            'manage_link_resend' => new Autowire(service: 'limiter.manage_link_resend'),
            'invalid_link_token_ip' => new Autowire(service: 'limiter.invalid_link_token_ip'),
            'pdf_account' => new Autowire(service: 'limiter.pdf_account'),
            'export_account' => new Autowire(service: 'limiter.export_account'),
            'csv_import_account' => new Autowire(service: 'limiter.csv_import_account'),
            'data_download_account' => new Autowire(service: 'limiter.data_download_account'),
            'email_change_account' => new Autowire(service: 'limiter.email_change_account'),
            'file_upload_account' => new Autowire(service: 'limiter.file_upload_account'),
            'manager_digest_event' => new Autowire(service: 'limiter.manager_digest_event'),
        ])]
        private readonly ContainerInterface $factories,
    ) {
    }

    public function get(string $name): RateLimiterFactoryInterface
    {
        if (isset($this->replacements[$name])) {
            return $this->replacements[$name];
        }
        if (!$this->factories->has($name)) {
            throw new \InvalidArgumentException(\sprintf('Limiteur inconnu : « %s ». Les limiteurs sont déclarés dans config/packages/rate_limiter.yaml.', $name));
        }

        $factory = $this->factories->get($name);
        \assert($factory instanceof RateLimiterFactoryInterface);

        return $factory;
    }

    /**
     * @internal outillage de test seulement
     */
    public function replace(string $name, RateLimiterFactoryInterface $factory): void
    {
        $this->replacements[$name] = $factory;
    }
}
