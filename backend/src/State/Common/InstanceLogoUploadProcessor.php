<?php

declare(strict_types=1);

namespace App\State\Common;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Account\Instance\InstanceSettingsStore;
use App\Domain\File\StoredFiles;
use App\Entity\Enum\StoredFilePurpose;
use App\Entity\InstanceSettings;
use App\Entity\StoredFile;
use App\Security\Audit\AuditLogger;
use App\Security\Session\CurrentSession;
use Doctrine\ORM\EntityManagerInterface;

/**
 * `uploadInstanceLogo` (INST-02, SEC-10) : l'image reçue, réencodée, devient le logo de l'instance.
 * Les logos précédents — remplacés, ou retirés par `removeInstanceLogo` — sont effacés.
 *
 * @implements ProcessorInterface<mixed, null>
 */
final readonly class InstanceLogoUploadProcessor implements ProcessorInterface
{
    public function __construct(
        private EntityManagerInterface $em,
        private StoredFiles $files,
        private InstanceSettingsStore $settings,
        private CurrentSession $current,
        private AuditLogger $audit,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): null
    {
        $logo = $this->files->receive(Operations::request($context), StoredFilePurpose::InstanceLogo, uploadedBy: $this->current->requireUser());

        /** @var list<string> $obsolete */
        $obsolete = $this->settings->synchronized(function (InstanceSettings $settings) use ($logo): array {
            /** @var list<StoredFile> $logos */
            $logos = $this->em->getRepository(StoredFile::class)->findBy(['purpose' => StoredFilePurpose::InstanceLogo]);
            if (!\in_array($logo, $logos, true)) {
                // Un envoi concurrent, plus récent, a déjà pris la place et effacé celui-ci.
                return [];
            }
            $settings->setLogoFileId($logo->id);
            $this->audit->log('instance.logo_updated');

            return array_map($this->files->remove(...), array_values(array_filter($logos, static fn (StoredFile $file): bool => $file !== $logo)));
        });

        foreach ($obsolete as $storageName) {
            $this->files->deleteContents($storageName);
        }

        return null;
    }
}
