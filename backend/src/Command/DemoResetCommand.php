<?php

declare(strict_types=1);

namespace App\Command;

use App\DataFixtures\ReferenceDate;
use App\Security\Demo\DemoReset;
use App\Security\Demo\DemoResetRefused;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * DEMO-02 : remet l'instance de démonstration à zéro. Lancée chaque jour par le processus de fond
 * (`DemoSchedule`), au premier démarrage (docker/php/entrypoint.sh) et par `make demo-reset`. Aucun
 * point d'API ne la déclenche (SEC-19), et aucune option ne contourne ses refus.
 */
#[AsCommand(name: 'app:demo:reset', description: 'Efface TOUTES les données et recharge les données d\'exemple (mode démonstration seulement, DEMO-02).')]
final readonly class DemoResetCommand
{
    public function __construct(private DemoReset $reset, private ReferenceDate $referenceDate)
    {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'Date de référence des données d\'exemple (AAAA-MM-JJ) ; par défaut, aujourd\'hui')]
        ?string $referenceDate = null,
        #[Option(description: 'Ne fait rien si l\'instance contient déjà des comptes (premier démarrage)')]
        bool $ifEmpty = false,
    ): int {
        try {
            if ($ifEmpty && !$this->reset->isEmpty()) {
                $io->writeln('Données déjà présentes : démonstration laissée en l\'état.');

                return Command::SUCCESS;
            }
            $deleted = $this->reset->reset($referenceDate);
        } catch (DemoResetRefused|\InvalidArgumentException $refusal) {
            $io->error($refusal->getMessage());

            return Command::FAILURE;
        }

        $io->success(\sprintf('Démonstration réinitialisée (date de référence : %s ; fichiers envoyés effacés : %d).', $this->referenceDate->get()->format('Y-m-d'), $deleted));

        return Command::SUCCESS;
    }
}
