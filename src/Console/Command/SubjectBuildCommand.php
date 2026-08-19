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
 * Installs a tool into the target and records the master its arm starts from.
 *
 * This is how a tool is added or moved to a new release. It is deliberately not
 * part of `target:setup`: the target is a TYPO3 installation and changes when
 * TYPO3 does, while a subject is a package under active development that may
 * change weekly. Coupling them would mean rebuilding a twenty-minute TYPO3
 * install to pick up a patch release — and rebuilding the masters of every
 * other tool along with it, which quietly changes what a comparison compares.
 *
 * Each subject is installed from the base master, never on top of another one.
 */
#[AsCommand(name: 'subject:build', description: 'Install a tool under test and record its master')]
final class SubjectBuildCommand extends BenchCommand
{
    protected function configure(): void
    {
        $this
            ->addArgument('subject', InputArgument::OPTIONAL, 'Subject name; omit to build every provisioned subject')
            ->addOption('target', 't', InputOption::VALUE_REQUIRED, 'Target to install into');
    }

    protected function handle(InputInterface $input, OutputInterface $output): int
    {
        $config = $this->bench->config();
        $subjects = $config->provisionedSubjects();

        $names = $input->getArgument('subject') !== null
            ? [$config->subject((string)$input->getArgument('subject'))->name]
            : array_map(static fn ($s): string => $s->name, $subjects);

        if ($names === []) {
            $this->io->warning('No subject is referenced by any provision — nothing to build.');

            return Command::SUCCESS;
        }

        $targetName = (string)($input->getOption('target') ?? '') ?: $config->matrix->firstTarget(array_keys($config->targets));
        $this->bench->subjectCheckouts()->ensure($subjects, function (string $message): void {
            $this->io->writeln(' ==> ' . $message);
        });
        $target = $this->bench->targets()->create($config->target($targetName), $subjects);

        $this->io->section(sprintf('%s in %s', implode(', ', $names), $targetName));
        $target->prepareSubjects($names, function (string $message): void {
            $this->io->writeln(' ==> ' . $message);
        });

        $this->io->success(sprintf(
            '%s ready — `bench subject:inspect <name>` reports what each one installs.',
            implode(', ', $names),
        ));

        return Command::SUCCESS;
    }
}
