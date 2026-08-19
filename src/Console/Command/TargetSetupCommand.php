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

/** Builds a target from scratch. Slow, and meant to be run rarely. */
#[AsCommand(name: 'target:setup', description: 'Build the system under test')]
final class TargetSetupCommand extends BenchCommand
{
    protected function configure(): void
    {
        $this
            ->addArgument('target', InputArgument::OPTIONAL, 'Target name; omit to build every configured target')
            ->addOption('recreate', null, InputOption::VALUE_NONE, 'Delete an existing target and build it again');
    }

    protected function handle(InputInterface $input, OutputInterface $output): int
    {
        $config = $this->bench->config();
        $names = $input->getArgument('target') !== null
            ? [(string)$input->getArgument('target')]
            : array_keys($config->targets);

        $recreate = (bool)$input->getOption('recreate');

        foreach ($names as $name) {
            $this->bench->subjectCheckouts()->ensure(
                $config->provisionedSubjects(),
                function (string $message): void {
                    $this->io->writeln(' ==> ' . $message);
                },
            );
            $target = $this->bench->targets()->create($config->target($name), $config->provisionedSubjects());
            $this->io->section(sprintf('target %s', $name));
            $target->setup($recreate, function (string $message): void {
                $this->io->writeln(' <info>==></info> ' . $message);
            });
        }

        $this->io->success('target setup complete');

        return Command::SUCCESS;
    }
}
