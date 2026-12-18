<?php

declare(strict_types=1);

namespace App\Tests\Registration;

use App\Tests\Activity\World\ActivityWorldContributor;
use App\Tests\Event\EventApiTestCase;
use App\Tests\Proposal\World\ProposalWorldContributor;
use App\Tests\Registration\World\RegistrationWorldContributor;

/**
 * Tests d'API des activités, propositions et inscriptions : monde de référence des évènements,
 * complété par celui de ces trois domaines.
 */
abstract class HostingApiTestCase extends EventApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach ([new ActivityWorldContributor(), new ProposalWorldContributor(), new RegistrationWorldContributor()] as $contributor) {
            $contributor->build($this->world);
        }
        $this->world->em()->flush();
    }
}
