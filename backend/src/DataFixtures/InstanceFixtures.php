<?php

declare(strict_types=1);

namespace App\DataFixtures;

use App\Account\Instance\InstanceSettingsStore;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Persistence\ObjectManager;

/**
 * Réglages de l'instance d'exemple (INST-02) : contact et textes légaux fictifs, pour que les pages
 * légales du site ne soient pas vides. Le nom reste celui de la configuration (`APP_INSTANCE_NAME`).
 */
final class InstanceFixtures extends Fixture
{
    public function __construct(private readonly ReferenceDate $referenceDate, private readonly InstanceSettingsStore $settings)
    {
    }

    public function load(ObjectManager $manager): void
    {
        $settings = $this->settings->current();
        $settings->setContactEmail('contact@demo.invalid');
        $settings->setLegalNotice('<p><strong>Données d\'exemple.</strong> Les personnes, les lieux et les évènements présentés ici sont fictifs.</p><p>Remplacez ce texte par les mentions légales de votre association.</p>');
        $settings->setPrivacyPolicy('<p><strong>Données d\'exemple.</strong> N\'enregistrez ici aucune donnée personnelle réelle.</p><p>Remplacez ce texte par la politique de confidentialité de votre association.</p>');
        $settings->touch($this->referenceDate->at('-90 days 10:00'));
        $manager->persist($settings);
        $manager->flush();
    }
}
