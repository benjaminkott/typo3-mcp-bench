<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Console\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use TYPO3\McpBench\Console\BenchCommand;
use TYPO3\McpBench\Support\BenchException;
use TYPO3\McpBench\Target\DdevTypo3Target;

/**
 * Writes a target's current database out as the fixture's committed one.
 *
 * The seed script stays the source: it is reviewable, diffable, and says what
 * the live state means. The captured file is the artefact the benchmark
 * actually runs against, because a file cannot half-apply the way a script can.
 * This command is the bridge between them, and the reason the file is not an
 * opaque blob nobody can regenerate.
 *
 * Run it after `target:setup` has seeded a target, then commit the result.
 */
#[AsCommand(name: 'fixture:capture', description: 'Capture a target\'s database as the fixture\'s committed one')]
final class FixtureCaptureCommand extends BenchCommand
{
    protected function configure(): void
    {
        $this
            ->addArgument('target', InputArgument::REQUIRED, 'Target whose database to capture')
            ->addArgument('fixture', InputArgument::OPTIONAL, 'Fixture to write it to; defaults to the target\'s only one');
    }

    protected function handle(InputInterface $input, OutputInterface $output): int
    {
        $config = $this->bench->config();
        $target = $this->bench->targets()->create($config->target((string)$input->getArgument('target')), $config->provisionedSubjects());

        if (!$target instanceof DdevTypo3Target) {
            throw new BenchException('only a ddev-typo3 target carries a database to capture');
        }

        $reason = $target->unavailableReason();
        if ($reason !== null) {
            throw new BenchException($reason);
        }

        $fixtures = $target->fixtureNames();
        $fixture = $input->getArgument('fixture');
        if ($fixture === null) {
            if (\count($fixtures) !== 1) {
                throw new BenchException(sprintf(
                    'target %s has %d fixtures — name the one to capture into: %s',
                    $target->name(),
                    \count($fixtures),
                    implode(', ', $fixtures) ?: '(none)',
                ));
            }
            $fixture = $fixtures[0];
        }

        $file = $target->captureFixtureDatabase((string)$fixture);

        $this->io->success(sprintf('captured %s (%s)', $file, $this->humanBytes(filesize($file) ?: 0)));
        $this->io->writeln(' Commit it: the next `target:setup` installs this file instead of running the seed.');

        return Command::SUCCESS;
    }

    private function humanBytes(int $bytes): string
    {
        return $bytes >= 1_000_000
            ? sprintf('%.1f MB', $bytes / 1_000_000)
            : sprintf('%.0f kB', $bytes / 1000);
    }
}
