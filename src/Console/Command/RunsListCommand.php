<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Console\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use TYPO3\McpBench\Console\BenchCommand;

/** The measurement history, newest first. */
#[AsCommand(name: 'runs:list', description: 'List recorded runs')]
final class RunsListCommand extends BenchCommand
{
    protected function handle(InputInterface $input, OutputInterface $output): int
    {
        $baseline = $this->bench->baselines()->pinned();
        $rows = [];

        foreach ($this->bench->runs()->list() as $run) {
            $manifest = $run->manifest();
            $summary = is_file($run->summaryFile()) ? \TYPO3\McpBench\Support\Json::readFile($run->summaryFile()) : [];
            $totals = (array)($summary['totals'] ?? []);
            $rows[] = [
                $run->id . ($baseline !== null && $baseline['run_id'] === $run->id ? ' *' : ''),
                (string)($manifest['label'] ?? ''),
                implode(',', (array)($manifest['matrix']['models'] ?? [])),
                implode(',', (array)($manifest['matrix']['provisions'] ?? [])),
                (string)($totals['rows'] ?? '?'),
                isset($totals['cost_usd']) ? sprintf('$%.3f', (float)$totals['cost_usd']) : '—',
            ];
        }

        if ($rows === []) {
            $this->io->writeln(' no runs yet — start one with <info>bench run</info>');

            return Command::SUCCESS;
        }

        $this->io->table(['run', 'label', 'models', 'provisions', 'rows', 'cost'], $rows);
        if ($baseline !== null) {
            $this->io->writeln(sprintf(' * pinned baseline (%s)', $baseline['note'] ?: 'no note'));
        }

        return Command::SUCCESS;
    }
}
