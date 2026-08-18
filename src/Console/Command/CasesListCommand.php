<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Console\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use TYPO3\McpBench\Console\BenchCommand;

/** Lists the cases and how each of them is graded. */
#[AsCommand(name: 'cases:list', description: 'List benchmark cases')]
final class CasesListCommand extends BenchCommand
{
    protected function configure(): void
    {
        $this->addOption('filter', 'f', InputOption::VALUE_REQUIRED, 'Glob over case id, family or tag');
    }

    protected function handle(InputInterface $input, OutputInterface $output): int
    {
        $filter = $input->getOption('filter');
        $cases = $this->bench->cases()->load($filter !== null ? [(string)$filter] : []);

        $rows = [];
        foreach ($cases as $case) {
            $grading = [];
            if ($case->expect->hasDeterministicChecks()) {
                $grading[] = $case->expect->script !== null ? 'script' : 'assertions';
            }
            if ($case->needsJudge()) {
                $grading[] = 'judge';
            }
            $rows[] = [
                $case->id,
                $case->family,
                $case->displayTitle(),
                implode('+', $grading),
                $case->trap !== null ? 'yes' : '—',
                $case->mutates ? 'yes' : '—',
            ];
        }

        $this->io->table(['id', 'family', 'title', 'graded by', 'trap', 'mutates'], $rows);
        $this->io->writeln(sprintf(' %d case(s)', \count($cases)));

        return Command::SUCCESS;
    }
}
