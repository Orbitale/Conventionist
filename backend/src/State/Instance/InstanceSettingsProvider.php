<?php

declare(strict_types=1);

namespace App\State\Instance;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Account\Instance\InstanceSettingsStore;
use App\ApiResource\Instance\InstanceLegal;
use App\ApiResource\Instance\InstanceSettingsView;
use App\Entity\InstanceSettings;
use App\Security\Demo\DemoMode;

/**
 * @implements ProviderInterface<InstanceLegal|InstanceSettingsView>
 */
final readonly class InstanceSettingsProvider implements ProviderInterface
{
    public function __construct(private InstanceSettingsStore $settings, private DemoMode $demo)
    {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): InstanceLegal|InstanceSettingsView
    {
        $settings = $this->settings->current();
        if (InstanceLegal::class === $operation->getClass()) {
            return new InstanceLegal($settings->getLegalNotice(), $settings->getPrivacyPolicy());
        }

        return $this->view($settings);
    }

    public function view(InstanceSettings $settings): InstanceSettingsView
    {
        return new InstanceSettingsView(
            $settings->getName(),
            $settings->getContactEmail(),
            $settings->getDefaultLocale(),
            $settings->getLegalNotice(),
            $settings->getPrivacyPolicy(),
            $settings->isRegistrationOpen(),
            $settings->isServiceWorkerEnabled(),
            $this->demo->isEnabled(),
            $settings->getVersion(),
        );
    }
}
