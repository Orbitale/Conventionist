<?php

declare(strict_types=1);

namespace App\State\Instance;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Account\Instance\InstanceSettingsStore;
use App\Entity\InstanceSettings;
use App\Security\Audit\AuditLogger;

/**
 * Retrait du logo : les réglages ne le désignent plus (le fichier lui-même est purgé par le
 * service de fichiers).
 *
 * @implements ProcessorInterface<mixed, null>
 */
final readonly class InstanceLogoProcessor implements ProcessorInterface
{
    public function __construct(private InstanceSettingsStore $settings, private AuditLogger $audit)
    {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): null
    {
        $this->settings->synchronized(function (InstanceSettings $settings): void {
            if (null !== $settings->getLogoFileId()) {
                $settings->setLogoFileId(null);
                $this->audit->log('instance.logo_removed');
            }
        });

        return null;
    }
}
