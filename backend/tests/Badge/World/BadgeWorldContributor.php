<?php

declare(strict_types=1);

namespace App\Tests\Badge\World;

use App\Entity\BadgeEntry;
use App\Entity\BadgeType;
use App\Entity\Enum\BadgeEntrySource;
use App\Entity\Enum\BadgeKind;
use App\Entity\Enum\EventStatus;
use App\Entity\Event;
use App\Tests\Security\World\MatrixWorld;
use App\Tests\Security\World\WorldContributor;

/**
 * Monde de référence du chantier C5 (badges), aux noms de `matrix-drafts/WORLD-NEEDS-b.md`.
 *
 * | Nom | Contenu |
 * |---|---|
 * | `badgeTypeA` | liste libre « STAFF » de `eventA`, sans logo, version 1, trois entrées dont un doublon |
 * | `badgeEntryA` | entrée manuelle de `badgeTypeA`, avec ligne secondaire, version 1 |
 * | `badgeTypeVolunteerA`, `badgeTypeHostA` | types fournis de `eventA`, créés avec l'évènement, sans entrée |
 * | `badgeTypeB`, `badgeEntryB`, `badgeTypeVolunteerB`, `badgeTypeHostB` | symétriques sur `eventB` |
 */
final class BadgeWorldContributor implements WorldContributor
{
    public function order(): int
    {
        return 60;
    }

    public function build(MatrixWorld $world): void
    {
        $em = $world->em();
        foreach (['A', 'B'] as $side) {
            $event = $world->get('event'.$side);
            \assert($event instanceof Event);
            foreach (['Volunteer' => BadgeKind::Volunteer, 'Host' => BadgeKind::Host] as $name => $kind) {
                $provided = $em->getRepository(BadgeType::class)->findOneBy(['event' => $event, 'kind' => $kind]);
                \assert(null !== $provided);
                $world->set('badgeType'.$name.$side, $provided);
            }

            $type = new BadgeType($event, 'Staff', 'STAFF', '#224466');
            $type->position = 2;
            $em->persist($type);
            $world->set('badgeType'.$side, $type);

            $world->set('badgeEntry'.$side, $this->entry($world, $type, 'Camille Durand', 'Direction'));
            $this->entry($world, $type, 'Camille Durand', null);
            $this->entry($world, $type, 'Élodie Zola', 'Régie');
        }
        $em->flush();
    }

    public function applyState(MatrixWorld $world, string $resource, string $state): bool
    {
        if (!\in_array($resource, ['badge-type', 'badge-entry'], true) || 'event_archived' !== $state) {
            return false;
        }
        $em = $world->em();
        $em->flush();
        $em->getConnection()->update('event', ['status' => EventStatus::Archived->value], ['id' => $world->scalar('eventA')]);
        $em->clear();

        return true;
    }

    private function entry(MatrixWorld $world, BadgeType $type, string $name, ?string $secondaryLine): BadgeEntry
    {
        $entry = new BadgeEntry($type, BadgeEntrySource::Manual, $name, $world->now());
        $entry->secondaryLine = $secondaryLine;
        $world->em()->persist($entry);

        return $entry;
    }
}
