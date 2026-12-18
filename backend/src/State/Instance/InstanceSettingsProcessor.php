<?php

declare(strict_types=1);

namespace App\State\Instance;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Account\Email\EmailCanonicalizer;
use App\Account\Instance\InstanceSettingsStore;
use App\ApiResource\Instance\Input\UpdateInstanceSettingsInput;
use App\ApiResource\Instance\InstanceSettingsView;
use App\Entity\InstanceSettings;
use App\Security\Audit\AuditLogger;
use App\Security\Http\ApiProblemException;
use App\Security\Http\Violations;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerInterface;

/**
 * @implements ProcessorInterface<UpdateInstanceSettingsInput, InstanceSettingsView>
 */
final readonly class InstanceSettingsProcessor implements ProcessorInterface
{
    public function __construct(
        private InstanceSettingsStore $settings,
        private InstanceSettingsProvider $provider,
        #[Autowire(service: 'html_sanitizer.sanitizer.app.rich_text_sanitizer')]
        private HtmlSanitizerInterface $sanitizer,
        private EntityManagerInterface $em,
        private AuditLogger $audit,
        private ClockInterface $clock,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): InstanceSettingsView
    {
        if (!\in_array($data->defaultLocale, $this->settings->locales(), true)) {
            Violations::fail(['defaultLocale' => 'locale.unsupported']);
        }

        return $this->settings->synchronized(function (InstanceSettings $settings) use ($data): InstanceSettingsView {
            if ($settings->getVersion() !== $data->version) {
                throw ApiProblemException::conflict('stale_object', 'Les réglages ont été modifiés entre-temps.', ['currentVersion' => $settings->getVersion()]);
            }

            $changed = [];
            $before = $this->snapshot($settings);
            $settings->setName(trim($data->name));
            $settings->setContactEmail(null === $data->contactEmail || '' === trim($data->contactEmail) ? null : EmailCanonicalizer::canonicalize($data->contactEmail));
            $settings->setDefaultLocale($data->defaultLocale);
            $settings->setLegalNotice($this->sanitizer->sanitize($data->legalNotice));
            $settings->setPrivacyPolicy($this->sanitizer->sanitize($data->privacyPolicy));
            $settings->setRegistrationOpen(true === $data->registrationOpen);
            $settings->setServiceWorkerEnabled(true === $data->serviceWorkerEnabled);
            foreach ($this->snapshot($settings) as $field => $value) {
                if ($before[$field] !== $value) {
                    $changed[] = $field;
                }
            }
            if ([] !== $changed) {
                $settings->touch($this->clock->now());
                $this->em->flush();
                $this->audit->log('instance.settings_updated', null, ['fields' => $changed]);
            }

            return $this->provider->view($settings);
        });
    }

    /**
     * @return array<string, scalar|null>
     */
    private function snapshot(InstanceSettings $s): array
    {
        return [
            'name' => $s->getName(),
            'contactEmail' => $s->getContactEmail(),
            'defaultLocale' => $s->getDefaultLocale(),
            'legalNotice' => $s->getLegalNotice(),
            'privacyPolicy' => $s->getPrivacyPolicy(),
            'registrationOpen' => $s->isRegistrationOpen(),
            'serviceWorkerEnabled' => $s->isServiceWorkerEnabled(),
        ];
    }
}
