<?php

declare(strict_types=1);

namespace App\Tests\Registration\World;

use App\Entity\Enum\SignedLinkPurpose;
use App\Entity\Volunteer;
use App\Security\SignedLink\SignedLinks;
use App\Tests\Activity\World\HostedWorld;
use App\Tests\Security\Tooling\Services;
use App\Tests\Security\World\MatrixWorld;
use App\Tests\Security\World\WorldContributor;

/**
 * Noms communs aux chantiers C3b et C4, fournis par C4 : `volunteerManageToken` (« lien valide d'un
 * autre objet » de `registration-public.yaml`), `freeStartsAt` et `freeEndsAt` (plage libre de
 * `proposal.yaml`). Exécuté en dernier, ce contributeur ne crée que ceux qui manquent.
 */
final class SharedNamesWorldContributor implements WorldContributor
{
    public function order(): int
    {
        return 900;
    }

    public function build(MatrixWorld $world): void
    {
        if (!$world->has('volunteerManageToken')) {
            $volunteer = HostedWorld::object($world, 'volunteerA', Volunteer::class);
            $world->set('volunteerManageToken', Services::get($world->container, SignedLinks::class)->issue($volunteer, SignedLinkPurpose::Manage, $volunteer->event->endsAt));
        }
        foreach (['freeStartsAt' => 'freeRangeAStartsAt', 'freeEndsAt' => 'freeRangeAEndsAt'] as $name => $source) {
            if (!$world->has($name)) {
                $world->set($name, $world->scalar($source));
            }
        }
    }

    public function applyState(MatrixWorld $world, string $resource, string $state): bool
    {
        return false;
    }
}
