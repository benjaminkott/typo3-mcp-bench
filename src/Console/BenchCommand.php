<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use TYPO3\McpBench\Bench;
use TYPO3\McpBench\Support\BenchException;

/**
 * Shared plumbing for every command: the service graph, a styled output, and
 * one place where a deliberate failure becomes a readable message instead of a
 * stack trace. Anything that is not a {@see BenchException} keeps its trace,
 * because that one is a bug.
 */
abstract class BenchCommand extends Command
{
    protected SymfonyStyle $io;

    public function __construct(
        protected readonly Bench $bench,
    ) {
        parent::__construct();
    }

    final protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->io = new SymfonyStyle($input, $output);

        try {
            return $this->handle($input, $output);
        } catch (BenchException $e) {
            $this->io->error($e->getMessage());

            return Command::FAILURE;
        }
    }

    abstract protected function handle(InputInterface $input, OutputInterface $output): int;

    protected function formatRate(?float $rate): string
    {
        return $rate === null ? '—' : sprintf('%.0f%%', $rate * 100);
    }

    protected function formatDelta(?float $delta, string $unit = ''): string
    {
        if ($delta === null) {
            return '—';
        }
        $sign = $delta > 0 ? '+' : '';

        return sprintf('%s%s%s', $sign, rtrim(rtrim(number_format($delta, 4, '.', ''), '0'), '.') ?: '0', $unit);
    }
}
