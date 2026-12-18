<?php

declare(strict_types=1);

namespace App\DataFixtures;

use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Ajoute `--reference-date=AAAA-MM-JJ` à `doctrine:fixtures:load` (prioritaire sur la variable
 * d'environnement `FIXTURES_REFERENCE_DATE`).
 */
final readonly class ReferenceDateOption
{
    public function __construct(private ReferenceDate $referenceDate)
    {
    }

    #[AsEventListener(ConsoleEvents::COMMAND)]
    public function __invoke(ConsoleCommandEvent $event): void
    {
        $command = $event->getCommand();
        if ('doctrine:fixtures:load' !== $command?->getName()) {
            return;
        }

        if (!$command->getDefinition()->hasOption('reference-date')) {
            $command->addOption('reference-date', null, InputOption::VALUE_REQUIRED, 'Date de référence des données d\'exemple (AAAA-MM-JJ)');
        }
        $value = $event->getInput()->getParameterOption('--reference-date', null);
        if (\is_string($value) && '' !== $value) {
            $this->referenceDate->set($value);
        }
    }
}
