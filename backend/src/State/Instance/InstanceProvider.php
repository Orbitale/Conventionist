<?php

declare(strict_types=1);

namespace App\State\Instance;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Account\Instance\InstanceSettingsStore;
use App\ApiResource\Instance\DemoAccount;
use App\ApiResource\Instance\Instance;
use App\DataFixtures\DemoAccounts;
use App\Security\Demo\DemoMode;
use App\Security\Demo\DemoSchedule;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * @implements ProviderInterface<Instance>
 */
final readonly class InstanceProvider implements ProviderInterface
{
    public function __construct(
        private InstanceSettingsStore $settings,
        private DemoMode $demo,
        private ClockInterface $clock,
        #[Autowire(param: 'app.version')]
        private string $version,
        #[Autowire(param: 'app.min_client_version')]
        private string $minClientVersion,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): Instance
    {
        $settings = $this->settings->current();
        $default = $settings->getDefaultLocale();
        $locales = [$default, ...array_values(array_filter($this->settings->locales(), static fn (string $l): bool => $l !== $default))];

        $demoAccounts = [];
        if ($this->demo->isEnabled()) {
            foreach (DemoAccounts::ACCOUNTS as $role => [$email]) {
                $demoAccounts[] = new DemoAccount($role, $email, DemoAccounts::PASSWORD);
            }
        }

        return new Instance(
            $settings->getName(),
            $this->version,
            $this->minClientVersion,
            $locales,
            $this->demo->isEnabled(),
            null !== $settings->getLogoFileId() ? '/api/files/'.$settings->getLogoFileId()->toRfc4122() : null,
            $settings->isRegistrationOpen() && !$this->demo->isEnabled(),
            $settings->isServiceWorkerEnabled() ? 'on' : 'off',
            $settings->getContactEmail(),
            $demoAccounts,
            $this->demo->isEnabled() ? DemoSchedule::nextReset($this->clock->now()) : null,
        );
    }
}
