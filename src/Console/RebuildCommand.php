<?php

declare(strict_types=1);

/*
 * This file is part of the inuitcrm project.
 *
 * (c) Enzo Brigati <pro.enzobrg@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Console;

use App\Application\Metadata\MetadataRegistry;
use App\Infrastructure\Persistence\Schema\SchemaRebuilder;
use App\Infrastructure\Translation\MetadataTranslator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Applique les métadonnées au schéma réel (apply-direct, ADR n°11).
 *
 * Politique : l'additif s'applique seul ; dès qu'un DROP (table/colonne) apparaît, on n'applique
 * rien sans `--force` — un rebuild doit laisser la base *exactement* à l'état des métadonnées,
 * pas dans un entre-deux. `--dry-run` montre le SQL sans rien exécuter.
 *
 * Signale aussi les libellés manquants : c'est le seul point qui balaie toutes les entités, et
 * une clé absente est invisible autrement — elle s'affiche en nom technique, sans erreur.
 */
#[AsCommand(
    name: 'crm:rebuild',
    description: 'Diffe les métadonnées contre la base et matérialise le schéma (apply-direct).',
)]
final class RebuildCommand extends Command
{
    public function __construct(
        private readonly SchemaRebuilder $rebuilder,
        private readonly MetadataRegistry $registry,
        private readonly MetadataTranslator $translator,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Affiche le SQL sans l\'exécuter.')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Autorise les opérations destructrices (DROP).');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        // Avant toute sortie anticipée : un schéma déjà synchronisé n'exempte pas les libellés.
        $this->reportMissingLabels($io);

        $plan = $this->rebuilder->plan();

        if ($plan->isEmpty()) {
            $io->success('Schéma déjà synchronisé — aucune modification.');

            return Command::SUCCESS;
        }

        if (true === $input->getOption('dry-run')) {
            $io->section(\sprintf('%d requête(s) à appliquer', \count($plan->statements)));
            $io->listing($plan->statements);

            if ($plan->hasDestructive()) {
                $io->warning('Contient des opérations destructrices — nécessitera --force.');
            }

            return Command::SUCCESS;
        }

        if ($plan->hasDestructive() && true !== $input->getOption('force')) {
            $io->error(\sprintf('%d opération(s) destructrice(s) bloquée(s) :', \count($plan->destructive)));
            $io->listing($plan->destructive);
            $io->note('Relancer avec --force pour les appliquer.');

            return Command::FAILURE;
        }

        $this->rebuilder->apply($plan);
        $io->success(\sprintf('%d requête(s) appliquée(s).', \count($plan->statements)));

        return Command::SUCCESS;
    }

    /**
     * Avertit sans bloquer : un libellé manquant dégrade l'affichage, il ne corrompt rien.
     * Faire échouer le rebuild pour ça empêcherait de matérialiser un schéma valide.
     */
    private function reportMissingLabels(SymfonyStyle $io): void
    {
        $missing = $this->translator->missingKeys($this->registry->entities());

        if ([] === $missing) {
            return;
        }

        $io->warning(\sprintf('%d libellé(s) manquant(s) dans le catalogue « %s » :', \count($missing), MetadataTranslator::DOMAIN));
        $io->listing($missing);
    }
}
