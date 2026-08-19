<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Console\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use TYPO3\McpBench\Console\BenchCommand;
use TYPO3\McpBench\Sandbox\Sandbox;
use TYPO3\McpBench\Support\BenchException;

/**
 * Checks everything a sweep depends on, before a sweep depends on it.
 *
 * Ordered from cheapest to most expensive to fix, and deliberately verbose
 * about what it found rather than just passing or failing: most of the time it
 * is run because something already went wrong.
 */
#[AsCommand(name: 'doctor', description: 'Check configuration, harnesses, targets and containment')]
final class DoctorCommand extends BenchCommand
{
    protected function handle(InputInterface $input, OutputInterface $output): int
    {
        $this->io->title('typo3-mcp-bench doctor');
        $problems = 0;

        $this->io->section('Paths');
        $this->io->definitionList(
            ['repository' => $this->bench->paths->root],
            ['cases' => $this->bench->paths->cases()],
            ['runs' => $this->bench->paths->runs()],
            ['targets' => $this->bench->paths->targets()],
            ['sandbox homes' => $this->bench->paths->session()],
            ['scratch (var/)' => $this->bench->paths->var()],
        );

        $this->io->section('Host tools');
        $rows = [];
        foreach (['php' => true, 'git' => true, 'ddev' => false, 'node' => false, 'npm' => false] as $binary => $required) {
            $found = $this->which($binary);
            $rows[] = [$binary, $found ?? '—', $found !== null ? 'ok' : ($required ? 'MISSING' : 'optional')];
            if ($found === null && $required) {
                ++$problems;
            }
        }
        $this->io->table(['tool', 'path', 'status'], $rows);

        $this->io->section('Configuration');
        try {
            $config = $this->bench->config();
            $this->io->definitionList(
                ['file' => $config->sourceFile],
                ['harnesses' => implode(', ', array_keys($config->harnesses)) ?: '(none)'],
                ['models' => implode(', ', array_keys($config->models)) ?: '(none)'],
                ['mcp servers' => implode(', ', array_keys($config->mcpServers)) ?: '(none)'],
                ['skill sets' => implode(', ', array_keys($config->skillSets)) ?: '(none)'],
                ['provisions' => implode(', ', array_keys($config->provisions)) ?: '(none)'],
                ['targets' => implode(', ', array_keys($config->targets)) ?: '(none)'],
            );
        } catch (BenchException $e) {
            $this->io->error($e->getMessage());

            return Command::FAILURE;
        }

        $this->io->section('Cases');
        try {
            $cases = $this->bench->cases()->load();
            $families = [];
            foreach ($cases as $case) {
                $families[$case->family] = ($families[$case->family] ?? 0) + 1;
            }
            $this->io->writeln(sprintf(' %d case(s): %s', \count($cases), $this->describeCounts($families)));
        } catch (BenchException $e) {
            $this->io->warning($e->getMessage());
            ++$problems;
        }

        $this->io->section('Arms');
        $arms = $this->bench->matrix()->expand($config);
        $armRows = [];
        foreach ($arms as $arm) {
            $armRows[] = [
                $arm->id(),
                $arm->harness->name,
                $arm->model->id,
                $arm->provision->name . ($arm->isControl() ? ' (control)' : ''),
                $arm->target->name,
            ];
        }
        $this->io->table(['arm', 'harness', 'model', 'provision', 'target'], $armRows);

        $this->io->section('Preflight');
        $preflight = $this->bench->sweep()->preflight($arms);
        if ($preflight === []) {
            $this->io->writeln(' <info>all arms are runnable</info>');
        } else {
            foreach ($preflight as $problem) {
                $this->io->writeln(' <comment>·</comment> ' . $problem);
            }
            $problems += \count($preflight);
        }

        $this->io->section('Containment');
        $this->io->writeln(sprintf(
            ' Agent processes run with HOME, XDG_* and TMPDIR inside %s, under a name that says nothing.',
            $this->bench->paths->session(),
        ));
        $this->io->writeln(Sandbox::isolatesProcesses()
            ? ' They run in a private PID namespace: a `ps` from inside sees only the agent.'
            : ' <comment>They share this machine\'s process table. A `ps` from inside reads the sweep\'s'
                . ' own command line, which names every arm — and any other work running from this'
                . ' checkout. Enable unprivileged user namespaces, or read results from this machine'
                . ' knowing the agents could see they were being measured.</comment>');
        foreach ($config->harnesses as $harness) {
            $sandbox = $harness->sandbox;
            $this->io->writeln(sprintf(
                ' %-12s inherits env: %s   links: %s',
                $harness->name,
                implode(', ', $sandbox->inheritEnv) ?: '(none)',
                implode(', ', array_keys($sandbox->link)) ?: '(none)',
            ));
        }

        $this->io->newLine();
        if ($problems > 0) {
            $this->io->warning(sprintf('%d problem(s) found', $problems));

            return Command::FAILURE;
        }
        $this->io->success('ready to run');

        return Command::SUCCESS;
    }

    /** @param array<string, int> $counts */
    private function describeCounts(array $counts): string
    {
        ksort($counts);
        $parts = [];
        foreach ($counts as $key => $count) {
            $parts[] = sprintf('%s %d', $key, $count);
        }

        return implode(', ', $parts) ?: '(none)';
    }

    private function which(string $binary): ?string
    {
        $path = trim((string)shell_exec('command -v ' . escapeshellarg($binary) . ' 2>/dev/null'));

        return $path !== '' ? $path : null;
    }
}
