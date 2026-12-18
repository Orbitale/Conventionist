<?php

declare(strict_types=1);

namespace App\State\Event;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\ApiResource\Common\StoredFileInfo;
use App\Domain\File\StoredFiles;
use App\Entity\Enum\StoredFilePurpose;
use App\Entity\Event;
use App\Security\Http\Violations;
use App\Security\Session\CurrentSession;
use Doctrine\ORM\EntityManagerInterface;

/**
 * `uploadEventFile` (EVT-04, BADGE-04, SEC-10) : couverture (`purpose=event_cover`) ou logo de badge
 * (`purpose=badge_logo`), rattaché à l'évènement de l'URL et à son quota. Le droit
 * (`EVENT_MANAGE`) est décidé par la règle de l'opération.
 *
 * @implements ProcessorInterface<mixed, StoredFileInfo>
 */
final readonly class EventFileProcessor implements ProcessorInterface
{
    public function __construct(private EntityManagerInterface $em, private StoredFiles $files, private CurrentSession $current)
    {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): StoredFileInfo
    {
        $event = $this->em->find(Event::class, Api::uuid($uriVariables['id'] ?? null) ?? throw Api::notFound()) ?? throw Api::notFound();
        $request = Api::request($context);
        $purpose = match ($request->query->getString('purpose')) {
            StoredFilePurpose::EventCover->value => StoredFilePurpose::EventCover,
            StoredFilePurpose::BadgeLogo->value => StoredFilePurpose::BadgeLogo,
            // Un fond de plan ou un logo d'instance ne s'envoie jamais par un évènement.
            default => Violations::fail(['purpose' => 'purpose.invalid']),
        };

        return StoredFiles::info($this->files->receive($request, $purpose, event: $event, uploadedBy: $this->current->requireUser()));
    }
}
