<?php

declare(strict_types=1);

namespace App\State\Badge;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\Domain\Badge\BadgeText;
use App\Entity\BadgeEntry;
use App\Entity\BadgeType;
use App\Entity\Event;
use App\State\Common\Operations;
use App\State\Common\Pages;
use App\State\Common\SubjectProvider;

/**
 * Lectures des badges : types d'un évènement, entrées d'un type. Ne recalcule rien (SEC-13) :
 * l'interface appelle `refreshBadgeEntries` à l'ouverture d'une liste.
 *
 * @implements ProviderInterface<object>
 */
final readonly class BadgeProvider implements ProviderInterface
{
    public function __construct(
        private SubjectProvider $subjects,
        private BadgeView $view,
        private BadgeEntries $entries,
        private Pages $pages,
    ) {
    }

    /**
     * @return iterable<object>
     */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): iterable
    {
        return match ($id = Operations::id($operation)) {
            'listBadgeTypes' => $this->view->types($this->subjects->require(Event::class, $uriVariables)),
            'listBadgeEntries' => $this->pages->ofList(
                array_map(BadgeView::entry(...), $this->filtered($this->subjects->require(BadgeType::class, $uriVariables), $context)),
                $operation,
                $context,
            ),
            default => throw new \LogicException(\sprintf('Opération non prise en charge : %s.', $id)),
        };
    }

    /**
     * Recherche insensible à la casse et aux accents, sur le nom et la ligne secondaire.
     *
     * @param array<string, mixed> $context
     *
     * @return list<BadgeEntry>
     */
    private function filtered(BadgeType $type, array $context): array
    {
        $query = Operations::request($context)->query;
        $flag = $query->getString('flag');
        $search = BadgeText::sortKey(BadgeText::line($query->getString('search')));

        return array_values(array_filter($this->entries->ordered($type), static fn (BadgeEntry $entry): bool => match ($flag) {
            'to_remove' => $entry->toRemove,
            'to_verify' => $entry->toVerify,
            default => true,
        } && ('' === $search || str_contains(BadgeText::sortKey($entry->name.' '.$entry->secondaryLine), $search))));
    }
}
