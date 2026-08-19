<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Console\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use TYPO3\McpBench\Config\SubjectConfig;
use TYPO3\McpBench\Console\BenchCommand;

/**
 * What tools are defined, where they come from, and whether a target can run
 * them yet.
 *
 * The last column is the one worth reading: a subject only becomes runnable
 * once the target holds a master with that package installed, and that happens
 * at `target:setup`. Adding a subject to bench.yaml and going straight to
 * `bench run` is the mistake this table exists to catch.
 */
#[AsCommand(name: 'subject:list', description: 'List the tools under test and their state')]
final class SubjectListCommand extends BenchCommand
{
    protected function handle(InputInterface $input, OutputInterface $output): int
    {
        $config = $this->bench->config();

        if ($config->subjects === []) {
            $this->io->warning('No subjects defined. Add a `subjects:` block to bench.yaml.');

            return Command::SUCCESS;
        }

        $used = [];
        foreach ($config->provisions as $provision) {
            // The control's provision stores no subject, because "nothing to
            // install" and "no subject" are the same statement — so it is
            // matched by name instead.
            $subject = $provision->subject ?? ($provision->isControl() ? $provision->name : null);
            if ($subject !== null) {
                $used[$subject][] = $provision->name;
            }
        }

        $rows = [];
        foreach ($config->subjects as $name => $subject) {
            $provisions = $used[$name] ?? [];
            $rows[] = [
                $name,
                $this->source($subject),
                $subject->install === [] ? '—' : implode(' ', $subject->install),
                $provisions === [] ? '<comment>unused</comment>' : implode(', ', $provisions),
                $this->masters($subject),
            ];
        }

        $this->io->table(['subject', 'source', 'install', 'provisions', 'masters'], $rows);

        $unused = array_diff(array_keys($config->subjects), array_keys($used));
        if ($unused !== []) {
            $this->io->writeln(sprintf(
                ' <comment>Defined but not provisioned: %s. No master is built for these — add a provision'
                . " with `subject: <name>` to make one reachable.</comment>\n",
                implode(', ', $unused),
            ));
        }

        return Command::SUCCESS;
    }

    private function source(SubjectConfig $subject): string
    {
        if ($subject->isControl()) {
            return '<comment>nothing — the control</comment>';
        }
        if ($subject->path !== null) {
            $short = str_replace($this->bench->paths->root . '/', '', $subject->path);

            return sprintf('checkout %s', $short);
        }

        return sprintf('%s:%s%s', (string)$subject->package, $subject->version, $subject->dev ? ' (dev)' : '');
    }

    /** Which targets already hold a master for this subject — i.e. can run it today. */
    private function masters(SubjectConfig $subject): string
    {
        if ($subject->isControl()) {
            return 'n/a';
        }
        $ready = [];
        $missing = [];
        foreach ($this->bench->config()->targets as $targetName => $_) {
            if (is_dir($this->bench->paths->var('master', $targetName, $subject->name))) {
                $ready[] = $targetName;
            } else {
                $missing[] = $targetName;
            }
        }

        if ($ready === []) {
            return sprintf('<comment>none — run `bench target:setup %s --recreate`</comment>', $missing[0] ?? '<target>');
        }

        return implode(', ', $ready);
    }
}
