<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Console\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use TYPO3\McpBench\Console\BenchCommand;

/**
 * Returns a target to its pristine state.
 *
 * The sweep does this before every single run; this command exists for the
 * other case — an interrupted sweep that left a seeded fault or a half-applied
 * arm behind.
 */
#[AsCommand(name: 'target:reset', description: 'Restore a target to its clean baseline')]
final class TargetResetCommand extends BenchCommand
{
    protected function configure(): void
    {
        $this->addArgument('target', InputArgument::OPTIONAL, 'Target name; omit to reset every configured target');
    }

    protected function handle(InputInterface $input, OutputInterface $output): int
    {
        $config = $this->bench->config();
        $names = $input->getArgument('target') !== null
            ? [(string)$input->getArgument('target')]
            : array_keys($config->targets);

        foreach ($names as $name) {
            $this->io->write(sprintf(' resetting %s ... ', $name));
            $this->bench->targets()->create($config->target($name), $config->provisionedSubjects())->reset();
            $this->io->writeln('<info>done</info>');
        }

        return Command::SUCCESS;
    }
}
