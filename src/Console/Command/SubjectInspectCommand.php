<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Console\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use TYPO3\McpBench\Config\SubjectConfig;
use TYPO3\McpBench\Console\BenchCommand;
use TYPO3\McpBench\Sandbox\Sandbox;
use TYPO3\McpBench\Support\BenchException;
use TYPO3\McpBench\Support\Json;

/**
 * Installs one tool into the target and reports what it actually produced.
 *
 * The question this answers is the one nobody can answer from a README: what
 * does this package put into a project, and does this harness even see it. It
 * runs the real install command against a real target and reads the result off
 * the filesystem — no model, no cost, a few seconds.
 *
 * Run it whenever a subject is added, and again after the package releases. A
 * server that stops registering, an installer that starts writing a format the
 * harness cannot read, a skill set that grew — all of them show up here as a
 * changed footprint, and all of them would otherwise show up as an unexplained
 * movement in a benchmark result.
 */
#[AsCommand(name: 'subject:inspect', description: 'Install a tool under test and report what it provides')]
final class SubjectInspectCommand extends BenchCommand
{
    protected function configure(): void
    {
        $this
            ->addArgument('subject', InputArgument::REQUIRED, 'Subject name from the `subjects:` section')
            ->addOption('target', 't', InputOption::VALUE_REQUIRED, 'Target to install into')
            ->addOption('harness', null, InputOption::VALUE_REQUIRED, 'Harness whose configuration the installer writes for')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Emit the inventory as JSON');
    }

    protected function handle(InputInterface $input, OutputInterface $output): int
    {
        $config = $this->bench->config();
        $subject = $config->subject((string)$input->getArgument('subject'));

        $targetName = (string)($input->getOption('target') ?? '') ?: $config->matrix->firstTarget(array_keys($config->targets));
        $harnessName = (string)($input->getOption('harness') ?? '') ?: $config->matrix->firstHarness(array_keys($config->harnesses));

        $harness = $config->harness($harnessName);
        $target = $this->bench->targets()->create($config->target($targetName), $config->provisionedSubjects());
        $adapter = $this->bench->adapters()->get($harness->adapter);

        $unavailable = $target->unavailableReason();
        if ($unavailable !== null) {
            throw new BenchException(sprintf("cannot inspect %s: %s", $subject->name, $unavailable));
        }

        $sandbox = Sandbox::create($this->bench->paths, 'subject-inspect', $subject->name, $harness->sandbox);

        // Progress goes to stderr under --json, so the inventory on stdout is a
        // document a pipe can read rather than a document with a header on it.
        $asJson = (bool)$input->getOption('json');
        $note = function (string $message) use ($asJson): void {
            $this->io->getErrorStyle()->writeln($asJson ? $message : ' <comment>' . $message . '</comment>');
        };

        if (!$asJson) {
            $this->io->section(sprintf('%s in %s under %s', $subject->name, $targetName, $harnessName));
        }

        // Start from the master that has the package installed but not yet
        // configured, so the difference measured below is the install command's
        // doing and nothing else.
        $note('restoring the master with the package installed');
        $target->reset($subject->name);

        $note(sprintf('running %s', implode(' ', $subject->install)));
        $shell = implode(' ', array_map(
            escapeshellarg(...),
            array_map(
                static fn (string $part): string => str_replace('${harness}', $harnessName, $part),
                $subject->install,
            ),
        ));
        $result = $target->exec($shell, $subject->installEnv, 600);
        if (!$result->isSuccessful()) {
            $this->io->error(trim(substr($result->stderr ?: $result->stdout, -1500)));

            return Command::FAILURE;
        }

        $footprint = $target->changesSinceReset($subject->name);
        $attached = $adapter->attachedMcpServers($target->workspace(), $sandbox, $harness);

        $grouped = $this->classify($footprint);

        if ($asJson) {
            $output->writeln(Json::encode([
                'subject' => $subject->name,
                'target' => $targetName,
                'harness' => $harnessName,
                'attached_servers' => $attached,
                'footprint' => $footprint,
                'grouped' => $grouped,
            ], pretty: true));
        } else {
            $this->report($subject, $harnessName, $attached, $grouped, $footprint);
        }

        // Left as we found it. An inspection is a read, and a target the next
        // sweep would start from a configured state is not one.
        $target->reset($subject->name);

        return $attached === [] ? Command::FAILURE : Command::SUCCESS;
    }

    /**
     * @param list<string>                $attached
     * @param array<string, list<string>> $grouped
     * @param list<string>                $footprint
     */
    private function report(SubjectConfig $subject, string $harnessName, array $attached, array $grouped, array $footprint): void
    {
        $this->io->newLine();

        if ($attached === []) {
            $this->io->warning(sprintf(
                "The installer ran but %s registers no MCP server this harness can see.\n"
                . "Several TYPO3 MCP packages write .mcp.json, which Claude Code reads and opencode does not.\n"
                . 'An arm provisioned this way voids rather than being scored as "the tool did not help".',
                $subject->name,
            ));
        } else {
            $this->io->writeln(sprintf(
                " <info>MCP servers visible to %s:</info> %s",
                $harnessName,
                implode(', ', $attached),
            ));
            $this->io->writeln(' <comment>`bench mcp:inspect` lists their tools; `bench tax` measures the context they cost.</comment>');
        }

        $this->io->newLine();
        $this->io->writeln(sprintf(' <info>%d path(s) written or changed</info>', \count($footprint)));

        foreach ($grouped as $kind => $paths) {
            if ($paths === []) {
                continue;
            }
            $this->io->newLine();
            $this->io->writeln(sprintf('  <info>%s</info>', $kind));
            foreach (\array_slice($paths, 0, 25) as $path) {
                $this->io->writeln('    ' . $path);
            }
            if (\count($paths) > 25) {
                $this->io->writeln(sprintf('    … and %d more', \count($paths) - 25));
            }
        }
        $this->io->newLine();
    }

    /**
     * Sorts the footprint into the four things a tool can equip an agent with.
     *
     * Rough on purpose — the classification is a reading aid, and the full list
     * is always printed underneath it. What matters is that a package shipping
     * skills and one shipping only a server are distinguishable at a glance.
     *
     * @param list<string> $footprint
     *
     * @return array<string, list<string>>
     */
    private function classify(array $footprint): array
    {
        $grouped = [
            'MCP configuration' => [],
            'agent instructions' => [],
            'skills' => [],
            'other' => [],
        ];

        foreach ($footprint as $path) {
            $lower = strtolower($path);
            $kind = match (true) {
                str_contains($lower, 'mcp.json') || str_contains($lower, 'opencode.json') => 'MCP configuration',
                str_contains($lower, 'skill') => 'skills',
                str_contains($lower, 'agents.md') || str_contains($lower, 'claude.md')
                    || str_contains($lower, 'instruction') || str_contains($lower, 'guideline') => 'agent instructions',
                default => 'other',
            };
            $grouped[$kind][] = $path;
        }

        return $grouped;
    }
}
