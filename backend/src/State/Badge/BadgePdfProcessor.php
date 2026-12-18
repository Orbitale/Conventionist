<?php

declare(strict_types=1);

namespace App\State\Badge;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\ApiResource\Badge\GenerateBadgesInput;
use App\ApiResource\Badge\GenerateBlankBadgesInput;
use App\Badge\BadgeFace;
use App\Badge\BadgeRenderer;
use App\Badge\BadgeSheet;
use App\Badge\GenerationSlots;
use App\Badge\RenderingTimeout;
use App\Domain\Badge\Audit\Ref;
use App\Domain\Badge\BadgeLimits;
use App\Domain\Event\Audit\EventAudit;
use App\Domain\File\StoredFiles;
use App\Entity\BadgeEntry;
use App\Entity\BadgeType;
use App\Security\Audit\AuditLogger;
use App\Security\Http\ApiProblemException;
use App\Security\Http\Strict;
use App\Security\Http\Violations;
use App\Security\RateLimit\RateLimitGuard;
use App\Security\Session\CurrentSession;
use App\State\Common\SubjectProvider;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\String\UnicodeString;
use Symfony\Component\Uid\Uuid;

/**
 * Génération des PDF (BADGE-05, BADGE-06, SEC-16) : 500 badges et 60 s au plus, deux générations à
 * la fois par instance, débit limité par compte, chaque génération journalisée. Un PDF contient des
 * noms : il n'est conservé ni sur le serveur, ni par le cache hors ligne.
 *
 * @implements ProcessorInterface<mixed, Response>
 */
final readonly class BadgePdfProcessor implements ProcessorInterface
{
    public function __construct(
        private EntityManagerInterface $em,
        private SubjectProvider $subjects,
        private BadgeEntries $entries,
        private BadgeRenderer $renderer,
        private GenerationSlots $slots,
        private StoredFiles $files,
        private RateLimitGuard $rateLimit,
        private CurrentSession $session,
        private AuditLogger $audit,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): Response
    {
        $type = $this->subjects->require(BadgeType::class, $uriVariables);
        if ($data instanceof GenerateBlankBadgesInput) {
            return $this->respond($type, $this->generate($type, array_fill(0, $data->count, new BadgeFace()), blank: true, selection: false));
        }
        if (!$data instanceof GenerateBadgesInput) {
            throw new \LogicException('Opération non prise en charge.');
        }

        $this->entries->refresh($type);
        $entries = null === $data->entryIds
            // Le type entier n'imprime pas ce qui est « à retirer » ; une sélection explicite, si.
            ? array_values(array_filter($this->entries->ordered($type), static fn (BadgeEntry $entry): bool => !$entry->toRemove))
            : $this->selection($type, $data->entryIds);
        if ([] === $entries) {
            Violations::fail(['entryIds' => 'badge.no_entries']);
        }
        if (\count($entries) > BadgeLimits::PER_GENERATION) {
            throw ApiProblemException::conflict('badge_limit', 'Trop de badges pour une seule génération : procédez par sélections.', ['limit' => BadgeLimits::PER_GENERATION, 'count' => \count($entries)]);
        }
        $pdf = $this->generate($type, array_map(static fn (BadgeEntry $entry): BadgeFace => new BadgeFace($entry->name, $entry->secondaryLine), $entries), blank: false, selection: null !== $data->entryIds);

        // Suivi d'impression (exploité en R2, BADGE-07) : sans incrément de version.
        $this->em->getConnection()->executeStatement(
            'UPDATE badge_entry SET last_generated_at = :now WHERE id IN (:ids)',
            ['now' => $this->clock->now()->format('Y-m-d H:i:sP'), 'ids' => array_map(static fn (BadgeEntry $entry): string => $entry->id->toRfc4122(), $entries)],
            ['ids' => ArrayParameterType::STRING],
        );

        return $this->respond($type, $pdf);
    }

    /**
     * Entrées demandées, dans l'ordre demandé, sans doublon. SEC-07 : toutes de CE type.
     *
     * @param list<Uuid> $ids
     *
     * @return list<BadgeEntry>
     */
    private function selection(BadgeType $type, array $ids): array
    {
        $known = [];
        foreach ($this->entries->ordered($type) as $entry) {
            $known[$entry->id->toRfc4122()] = $entry;
        }
        $selected = [];
        foreach ($ids as $id) {
            $key = $id->toRfc4122();
            $selected[$key] = $known[$key] ?? Violations::fail(['entryIds' => 'badge_entry.unknown']);
        }

        return array_values($selected);
    }

    /**
     * @param list<BadgeFace> $faces
     */
    private function generate(BadgeType $type, array $faces, bool $blank, bool $selection): string
    {
        $user = $this->session->requireUser();

        return $this->slots->run(function () use ($type, $faces, $blank, $selection, $user): string {
            $this->rateLimit->consume('pdf_account', $this->rateLimit->accountKey($user));
            try {
                $pdf = $this->renderer->render(new BadgeSheet($type->format, $type->kind, $type->event->name, $type->printedLabel, $type->color, $this->logo($type), $faces));
            } catch (RenderingTimeout) {
                throw new ApiProblemException(503, 'generation_timeout', 'La génération a pris trop de temps : procédez par sélections.');
            }
            $this->audit->log('badge.pdf.generated', new Ref\BadgeType($type->id), [
                'type' => $type->name,
                'count' => \count($faces),
                'blank' => $blank,
                'selection' => $selection,
                'format' => $type->format->value,
            ], EventAudit::scope($type->event), $user);

            return $pdf;
        });
    }

    private function logo(BadgeType $type): ?string
    {
        if (null === $type->logo) {
            return null;
        }
        try {
            return $this->files->contents($type->logo);
        } catch (\RuntimeException $error) {
            // Fichier manquant sur le disque : des badges sans logo valent mieux que pas de badges.
            $this->logger->error('Logo de badge illisible.', ['file' => $type->logo->id->toRfc4122(), 'exception' => $error]);

            return null;
        }
    }

    private function respond(BadgeType $type, string $pdf): Response
    {
        $label = trim((string) preg_replace('/[^a-z0-9]+/', '-', new UnicodeString($type->printedLabel)->ascii()->lower()->toString()), '-');
        $slug = (string) preg_replace('/[^a-z0-9-]+/', '-', $type->event->slug);

        return new Response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => \sprintf('attachment; filename="%s.pdf"', trim(\sprintf('badges-%s-%s', $slug, $label), '-')),
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ] + Strict::NO_OFFLINE_CACHE);
    }
}
