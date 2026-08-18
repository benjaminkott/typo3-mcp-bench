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
use TYPO3\McpBench\Support\BenchException;
use TYPO3\McpBench\Support\Json;

/** Grades the rows a checker could not decide. */
#[AsCommand(name: 'judge', description: 'Grade the answers awaiting a judge verdict')]
final class JudgeCommand extends BenchCommand
{
    protected function configure(): void
    {
        $this
            ->addArgument('run', InputArgument::OPTIONAL, 'Run id; defaults to the most recent run')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Re-judge rows that already have a verdict');
    }

    protected function handle(InputInterface $input, OutputInterface $output): int
    {
        $runs = $this->bench->runs();
        $runId = $input->getArgument('run');
        $run = $runId !== null ? $runs->find((string)$runId) : $runs->latest();
        if ($run === null) {
            throw new BenchException($runId !== null ? sprintf('no run "%s"', $runId) : 'no runs recorded yet');
        }

        $this->io->title(sprintf('Judging %s', $run->id));
        $judged = $this->bench->judge()->judge(
            $run,
            $this->bench->cases()->load(),
            function (string $message): void {
                $this->io->writeln($message);
            },
            (bool)$input->getOption('force'),
        );

        Json::writeFile($run->summaryFile(), $this->bench->aggregator()->summarise($run));
        $this->bench->webExporter()->exportIndex();

        $this->io->newLine();
        $this->io->success(sprintf('%d row(s) judged', $judged));

        return Command::SUCCESS;
    }
}
