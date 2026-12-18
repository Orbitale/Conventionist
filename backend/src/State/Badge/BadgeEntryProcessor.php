<?php

declare(strict_types=1);

namespace App\State\Badge;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\ApiResource\Badge\AddBadgeEntriesFromSourceInput;
use App\ApiResource\Badge\AddBadgeEntriesInput;
use App\ApiResource\Badge\BadgeEntriesChange;
use App\ApiResource\Badge\BadgeEntryForManager;
use App\ApiResource\Badge\UpdateBadgeEntryInput;
use App\Domain\Badge\Audit\Ref;
use App\Domain\Event\Audit\EventAudit;
use App\Entity\BadgeEntry;
use App\Entity\BadgeType;
use App\Entity\Enum\BadgeKind;
use App\Entity\VolunteerPost;
use App\Entity\VolunteerTeam;
use App\Security\Audit\AuditLogger;
use App\Security\Doctrine\Transaction;
use App\Security\Http\Violations;
use App\Security\RateLimit\RateLimitGuard;
use App\Security\Session\CurrentSession;
use App\State\Common\Operations;
use App\State\Common\SubjectProvider;
use App\State\Common\Versions;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Écritures sur les entrées de badge (BADGE-02, BADGE-03).
 *
 * @implements ProcessorInterface<mixed, BadgeEntriesChange|BadgeEntryForManager|null>
 */
final readonly class BadgeEntryProcessor implements ProcessorInterface
{
    public function __construct(
        private EntityManagerInterface $em,
        private SubjectProvider $subjects,
        private BadgeEntries $entries,
        private BadgePeople $people,
        private CurrentSession $session,
        private RateLimitGuard $rateLimit,
        private AuditLogger $audit,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): BadgeEntriesChange|BadgeEntryForManager|null
    {
        $id = Operations::id($operation);
        if ('deleteBadgeEntry' === $id) {
            $entry = $this->subjects->require(BadgeEntry::class, $uriVariables);
            Transaction::run($this->em, fn () => $this->em->remove($entry));

            return null;
        }
        if ($data instanceof UpdateBadgeEntryInput) {
            return $this->update($this->subjects->require(BadgeEntry::class, $uriVariables), $data);
        }

        $type = $this->subjects->require(BadgeType::class, $uriVariables);

        return match (true) {
            'refreshBadgeEntries' === $id => $this->entries->refresh($type),
            'deduplicateBadgeEntries' === $id => $this->entries->deduplicate($type),
            'importBadgeEntries' === $id => $this->import(self::free($type), Operations::request($context)),
            $data instanceof AddBadgeEntriesInput => $this->entries->addRows(self::free($type), BadgeInput::rows($data)),
            $data instanceof AddBadgeEntriesFromSourceInput => $this->fromSource(self::free($type), $data),
            default => throw new \LogicException(\sprintf('Opération non prise en charge : %s.', $id)),
        };
    }

    private static function free(BadgeType $type): BadgeType
    {
        return BadgeKind::Custom === $type->kind ? $type : throw BadgeTypeProcessor::provided();
    }

    /**
     * Enregistrer l'entrée vaut vérification du nom : « à vérifier » est levé. « À retirer » ne
     * dépend que de l'éligibilité.
     */
    private function update(BadgeEntry $entry, UpdateBadgeEntryInput $input): BadgeEntryForManager
    {
        $name = BadgeInput::text('name', $input->name);
        $secondaryLine = BadgeInput::optional('secondaryLine', $input->secondaryLine);
        Versions::guarded($this->em, $entry, $input->version, static function () use ($entry, $name, $secondaryLine): void {
            $entry->name = $name;
            $entry->secondaryLine = $secondaryLine;
            $entry->toVerify = false;
        });

        return BadgeView::entry($entry);
    }

    private function fromSource(BadgeType $type, AddBadgeEntriesFromSourceInput $input): BadgeEntriesChange
    {
        $event = $type->event;
        // SEC-07 : équipe et poste de CET évènement ; ils ne filtrent que des bénévoles.
        $errors = [];
        foreach (['teamId' => [VolunteerTeam::class, $input->teamId, 'team.unknown'], 'postId' => [VolunteerPost::class, $input->postId, 'post.unknown']] as $property => [$class, $id, $code]) {
            if (null === $id) {
                continue;
            }
            if ('volunteers' !== $input->source) {
                $errors[$property] = 'filter.volunteers_only';
            } elseif (true !== $this->em->find($class, $id)?->event->id->equals($event->id)) {
                $errors[$property] = $code;
            }
        }
        if ([] !== $errors) {
            Violations::fail($errors);
        }

        return $this->entries->addPeople($type, match ($input->source) {
            'volunteers' => $this->people->volunteers($event, $input->teamId, $input->postId),
            'hosts' => $this->people->hosts($event),
            'managers' => $this->people->managers($event),
            default => throw new \LogicException('Source inconnue.'),
        });
    }

    private function import(BadgeType $type, Request $request): BadgeEntriesChange
    {
        $user = $this->session->requireUser();
        $this->rateLimit->consume('csv_import_account', $this->rateLimit->accountKey($user));
        $change = $this->entries->addRows($type, BadgeInput::csv($request));
        $this->audit->log('badge.entries.imported', new Ref\BadgeType($type->id), ['type' => $type->name, 'count' => $change->added], EventAudit::scope($type->event), $user);

        return $change;
    }
}
