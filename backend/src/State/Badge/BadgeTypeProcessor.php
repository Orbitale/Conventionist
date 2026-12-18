<?php

declare(strict_types=1);

namespace App\State\Badge;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\ApiResource\Badge\BadgeTypeForManager;
use App\ApiResource\Badge\BadgeTypeInput;
use App\ApiResource\Badge\UpdateBadgeTypeInput;
use App\ApiResource\Common\DuplicateInput;
use App\Domain\File\StoredFiles;
use App\Entity\BadgeType;
use App\Entity\Enum\BadgeKind;
use App\Entity\Enum\StoredFilePurpose;
use App\Entity\Event;
use App\Entity\StoredFile;
use App\Security\Doctrine\Transaction;
use App\Security\Http\ApiProblemException;
use App\Security\Http\Violations;
use App\State\Common\Operations;
use App\State\Common\SubjectProvider;
use App\State\Common\Versions;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Écritures sur les types de badge et leur modèle (BADGE-01, BADGE-04).
 *
 * @implements ProcessorInterface<mixed, BadgeTypeForManager|null>
 */
final readonly class BadgeTypeProcessor implements ProcessorInterface
{
    public function __construct(
        private EntityManagerInterface $em,
        private SubjectProvider $subjects,
        private BadgeView $view,
        private BadgeEntries $entries,
        private StoredFiles $files,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): ?BadgeTypeForManager
    {
        if ($data instanceof BadgeTypeInput) {
            return $this->create($this->subjects->require(Event::class, $uriVariables), $data);
        }
        $type = $this->subjects->require(BadgeType::class, $uriVariables);
        if ('deleteBadgeType' === Operations::id($operation)) {
            $this->delete($type);

            return null;
        }

        return match (true) {
            $data instanceof UpdateBadgeTypeInput => $this->update($type, $data),
            $data instanceof DuplicateInput => $this->duplicate($type, $data),
            default => throw new \LogicException(\sprintf('Opération non prise en charge : %s.', Operations::id($operation))),
        };
    }

    public static function provided(): ApiProblemException
    {
        return ApiProblemException::conflict('provided_type', 'Ce type de badge est fourni : il est alimenté automatiquement et ne se supprime pas.');
    }

    private function create(Event $event, BadgeTypeInput $input): BadgeTypeForManager
    {
        $type = new BadgeType($event, BadgeInput::text('name', $input->name), BadgeInput::text('printedLabel', $input->printedLabel), strtolower($input->color));
        $type->format = $input->format;
        $type->logo = $this->logo($event, $input->logoId);
        Transaction::run($this->em, function () use ($type): void {
            $type->position = $this->nextPosition($type->event);
            $this->em->persist($type);
        });

        return $this->view->type($type);
    }

    private function update(BadgeType $type, UpdateBadgeTypeInput $input): BadgeTypeForManager
    {
        // Tous les refus d'abord : une entité modifiée puis refusée resterait sale dans l'unité de travail.
        $name = BadgeInput::text('name', $input->name);
        $label = BadgeInput::text('printedLabel', $input->printedLabel);
        $logo = $this->logo($type->event, $input->logoId);
        $obsolete = Versions::guarded($this->em, $type, $input->version, function () use ($type, $input, $name, $label, $logo): ?string {
            $previous = $type->logo;
            $type->name = $name;
            $type->printedLabel = $label;
            $type->color = strtolower($input->color);
            $type->format = $input->format;
            $type->logo = $logo;

            return null === $previous || $previous === $logo ? null : $this->files->removeIfUnreferenced($previous, [$type]);
        });
        $this->forget($obsolete);

        return $this->view->type($type);
    }

    /**
     * La copie est toujours une liste libre (API-CONTRACT) : même modèle, mêmes personnes, sauf
     * celles à retirer. Le logo, fichier du même évènement, est partagé.
     */
    private function duplicate(BadgeType $type, DuplicateInput $input): BadgeTypeForManager
    {
        $copy = new BadgeType($type->event, BadgeInput::text('name', $input->name), $type->printedLabel, $type->color);
        $copy->format = $type->format;
        $copy->logo = $type->logo;
        Transaction::run($this->em, function () use ($type, $copy): void {
            $copy->position = $this->nextPosition($type->event);
            $this->em->persist($copy);
            $this->entries->copy($type, $copy);
        });

        return $this->view->type($copy);
    }

    private function delete(BadgeType $type): void
    {
        if (BadgeKind::Custom !== $type->kind) {
            throw self::provided();
        }
        $this->forget(Transaction::run($this->em, function () use ($type): ?string {
            $this->em->remove($type);

            return null === $type->logo ? null : $this->files->removeIfUnreferenced($type->logo, [$type]);
        }));
    }

    /**
     * SEC-07 : le logo doit être un fichier envoyé pour les badges de CET évènement.
     */
    private function logo(Event $event, ?Uuid $id): ?StoredFile
    {
        if (null === $id) {
            return null;
        }
        $file = $this->em->find(StoredFile::class, $id);
        if (null === $file || StoredFilePurpose::BadgeLogo !== $file->purpose || true !== $file->event?->id->equals($event->id)) {
            Violations::fail(['logoId' => 'file.unknown']);
        }

        return $file;
    }

    private function nextPosition(Event $event): int
    {
        return 1 + (int) $this->em->createQueryBuilder()->select('COALESCE(MAX(t.position), 0)')->from(BadgeType::class, 't')
            ->where('t.event = :event')->setParameter('event', $event)->getQuery()->getSingleScalarResult();
    }

    /**
     * Contenu d'un logo que plus rien n'utilise, effacé une fois l'écriture validée.
     */
    private function forget(?string $storageName): void
    {
        if (null !== $storageName) {
            $this->files->deleteContents($storageName);
        }
    }
}
