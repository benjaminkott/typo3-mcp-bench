<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Console\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use TYPO3\McpBench\Console\BenchCommand;

/** Regenerates the JSON the web app reads. */
#[AsCommand(name: 'web:export', description: 'Rebuild runs/index.json for the web app')]
final class WebExportCommand extends BenchCommand
{
    protected function configure(): void
    {
        $this->addOption('rebuild', null, InputOption::VALUE_NONE, 'Recompute every run summary from its ledger');
    }

    protected function handle(InputInterface $input, OutputInterface $output): int
    {
        $result = $this->bench->webExporter()->exportIndex((bool)$input->getOption('rebuild'));
        $this->io->success(sprintf('%d run(s) indexed → %s', $result['runs'], $result['file']));

        return Command::SUCCESS;
    }
}
