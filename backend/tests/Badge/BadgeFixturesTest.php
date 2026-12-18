<?php

declare(strict_types=1);

namespace App\Tests\Badge;

use App\DataFixtures\BadgeFixtures;
use App\DataFixtures\EventFixtures;
use App\DataFixtures\ReferenceDate;
use App\Entity\Event;
use App\Tests\Security\Tooling\Services;
use Doctrine\Common\DataFixtures\ReferenceRepository;

/**
 * Données d'exemple des badges (DEMO-01), chargées sur l'évènement A du monde de référence.
 */
final class BadgeFixturesTest extends BadgeApiTestCase
{
    public function testFixturesArePrintable(): void
    {
        $em = $this->api->em();
        $event = $em->find(Event::class, $this->object('eventA', Event::class)->id);
        self::assertNotNull($event);
        $references = new ReferenceRepository($em);
        $references->addReference(EventFixtures::MAIN, $event);
        $fixtures = new BadgeFixtures(Services::get(static::getContainer(), ReferenceDate::class));
        $fixtures->setReferenceRepository($references);
        $fixtures->load($em);

        $api = $this->actor();
        $api->get('/api/events/'.$this->id('eventA').'/badge-types');
        self::assertStatus(200, $api);
        $types = array_column(self::rows($api->members()), null, 'printedLabel');
        self::assertSame(2, $types['PRESSE']['entryCount'] ?? null);
        $api->request('POST', '/api/badge-types/'.self::str($types['PRESSE']['id'] ?? null).'/pdf', [], ['Accept' => 'application/pdf']);
        self::assertStatus(200, $api);
        self::assertStringContainsString('Radio des dômes', PdfInspector::text($api->content()));
    }
}
