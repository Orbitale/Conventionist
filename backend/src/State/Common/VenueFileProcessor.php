<?php

declare(strict_types=1);

namespace App\State\Common;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\ApiResource\Common\StoredFileInfo;
use App\Domain\File\StoredFiles;
use App\Entity\Enum\StoredFilePurpose;
use App\Entity\Venue;
use App\Security\Session\CurrentSession;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `uploadVenueFile` (PLAN-02) : image de fond de plan, rattachée au lieu de l'URL (quota du lieu).
 * Le droit (`VENUE_MANAGE`) est décidé par la règle de l'opération.
 *
 * @implements ProcessorInterface<mixed, StoredFileInfo>
 */
final readonly class VenueFileProcessor implements ProcessorInterface
{
    public function __construct(private EntityManagerInterface $em, private StoredFiles $files, private CurrentSession $current)
    {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): StoredFileInfo
    {
        $id = Operations::uuid($uriVariables);
        $venue = null === $id ? null : $this->em->find(Venue::class, $id);
        if (null === $venue) {
            throw new NotFoundHttpException('Not Found');
        }

        return StoredFiles::info($this->files->receive(Operations::request($context), StoredFilePurpose::MapBackground, venue: $venue, uploadedBy: $this->current->requireUser()));
    }
}
