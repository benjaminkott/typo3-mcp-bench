<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Console\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use TYPO3\McpBench\Console\BenchCommand;

/**
 * Marks one run as the reference every later run is compared against.
 *
 * Deliberately a separate, explicit act. A baseline that drifts because it is
 * always "the previous run" hides slow regressions perfectly.
 */
#[AsCommand(name: 'baseline:pin', description: 'Pin a run as the reference baseline')]
final class BaselinePinCommand extends BenchCommand
{
    protected function configure(): void
    {
        $this
            ->addArgument('run', InputArgument::REQUIRED, 'Run id to pin')
            ->addOption('note', null, InputOption::VALUE_REQUIRED, 'Why this run is the reference', '');
    }

    protected function handle(InputInterface $input, OutputInterface $output): int
    {
        $runId = (string)$input->getArgument('run');
        $this->bench->baselines()->pin($runId, (string)$input->getOption('note'));
        $this->bench->webExporter()->exportIndex();
        $this->io->success(sprintf('%s is now the baseline', $runId));

        return Command::SUCCESS;
    }
}
