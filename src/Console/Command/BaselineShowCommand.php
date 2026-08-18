<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Console\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use TYPO3\McpBench\Console\BenchCommand;

/** Shows which run is pinned, and what it measured. */
#[AsCommand(name: 'baseline:show', description: 'Show the pinned baseline run')]
final class BaselineShowCommand extends BenchCommand
{
    protected function handle(InputInterface $input, OutputInterface $output): int
    {
        $pinned = $this->bench->baselines()->pinned();
        if ($pinned === null) {
            $this->io->writeln(' no baseline pinned — pin one with <info>bench baseline:pin <run-id></info>');

            return Command::SUCCESS;
        }

        $run = $this->bench->baselines()->pinnedRun();
        $this->io->definitionList(
            ['run' => $pinned['run_id']],
            ['pinned at' => $pinned['pinned_at']],
            ['note' => $pinned['note'] ?: '—'],
            ['still on disk' => $run !== null ? 'yes' : 'NO — the run directory is gone'],
        );

        return Command::SUCCESS;
    }
}
