<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Console\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use TYPO3\McpBench\Console\BenchCommand;
use TYPO3\McpBench\Storage\RunMigration;

/**
 * Brings recorded runs up to what the current format can say.
 *
 * Run directories are committed and read for years, so they fall behind the
 * version reading them. Most of that gap is harmless; two parts are not. A run
 * that cannot say which question it asked cannot be reviewed by anyone without
 * the matching commit of the cases, and a suite whose submissions carry no name
 * shows a hash where a name belongs.
 *
 * No number moves. Only facts that can be established are written — a prompt
 * when the case digest proves the wording is unchanged, a suite name when a
 * declared suite selects exactly those cases — and everything else is reported
 * and left alone. Dry by default, because rewriting a measurement archive is
 * not something to discover afterwards.
 */
#[AsCommand(name: 'runs:migrate', description: 'Record what older runs could not say, without changing any result')]
final class RunsMigrateCommand extends BenchCommand
{
    protected function configure(): void
    {
        $this->addOption('apply', null, InputOption::VALUE_NONE, 'Write the changes; without it, only report them');
    }

    protected function handle(InputInterface $input, OutputInterface $output): int
    {
        $apply = (bool)$input->getOption('apply');
        $migration = new RunMigration($this->bench->config(), $this->bench->cases());

        $touched = 0;
        foreach ($this->bench->runs()->list() as $run) {
            $result = $migration->migrate($run, $apply);
            if ($result['done'] === [] && $result['skipped'] === []) {
                continue;
            }

            $this->io->section($run->id);
            foreach ($result['done'] as $line) {
                $this->io->writeln(sprintf('  <info>%s</info> %s', $apply ? '==>' : 'would', $line));
            }
            foreach ($result['skipped'] as $line) {
                $this->io->writeln(sprintf('  <comment>·</comment> %s', $line));
            }
            $touched += \count($result['done']);
        }

        if ($touched === 0) {
            $this->io->success('every run already says what this version can record');

            return Command::SUCCESS;
        }

        if (!$apply) {
            $this->io->warning('nothing written — re-run with --apply');

            return Command::SUCCESS;
        }

        // Summaries and the index are derived from what just changed.
        $this->bench->webExporter()->exportIndex(rebuildSummaries: true);
        $this->io->success('runs migrated, summaries and index rebuilt');

        return Command::SUCCESS;
    }
}
