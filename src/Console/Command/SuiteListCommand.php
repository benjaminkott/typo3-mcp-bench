<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Console\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use TYPO3\McpBench\Console\BenchCommand;

/**
 * What can be asked, and how many questions each one is.
 *
 * The case count is resolved rather than declared, because a suite selects by
 * family, tag or glob: "cases: [lookup]" is one line that grows with the next
 * case added to that family, and the number is the only way to see that it did.
 */
#[AsCommand(name: 'suite:list', description: 'Named sets of cases a run can ask')]
final class SuiteListCommand extends BenchCommand
{
    protected function handle(InputInterface $input, OutputInterface $output): int
    {
        $config = $this->bench->config();

        $rows = [];
        foreach ($config->suites as $suite) {
            $cases = $this->bench->cases()->load($suite->cases);
            $rows[] = [
                $suite->name . ($suite->name === $config->run->suite ? ' (default)' : ''),
                $suite->cases === [] ? 'everything' : implode(', ', $suite->cases),
                (string)\count($cases),
                $this->wrap($suite->description ?? '—'),
            ];
        }

        $this->io->table(['suite', 'selects', 'cases', 'why'], $rows);
        $this->io->writeln(' <info>bench run --suite <name></info> asks one; a plain `bench run` asks the default.');

        return Command::SUCCESS;
    }

    private function wrap(string $text): string
    {
        return wordwrap(trim((string)preg_replace('/\s+/', ' ', $text)), 60, "\n");
    }
}
