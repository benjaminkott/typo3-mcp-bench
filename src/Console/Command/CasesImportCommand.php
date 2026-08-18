<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Console\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Yaml\Yaml;
use TYPO3\McpBench\Console\BenchCommand;
use TYPO3\McpBench\Support\BenchException;
use TYPO3\McpBench\Support\Fs;

/**
 * Converts the predecessor's `.task` files into case YAML.
 *
 * A migration aid, not a translator: the old format's `check` section is
 * arbitrary shell, so it is carried over verbatim as a script check rather than
 * guessed at as assertions. Family names are mapped to the readable ones, and
 * every imported case is marked for review — traps and rubrics have no
 * equivalent in the old format and have to be written by hand.
 */
#[AsCommand(name: 'cases:import', description: 'Import .task files from the predecessor benchmark')]
final class CasesImportCommand extends BenchCommand
{
    /** F-numbers say nothing to a reader; these names do. */
    private const FAMILY_MAP = [
        'F1' => 'lookup',
        'F2' => 'code-change',
        'F3' => 'diagnosis',
        'F4' => 'control',
    ];

    protected function configure(): void
    {
        $this
            ->addArgument('source', InputArgument::REQUIRED, 'Directory containing *.task files')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show what would be written, write nothing')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Overwrite existing case files');
    }

    protected function handle(InputInterface $input, OutputInterface $output): int
    {
        $source = (string)$input->getArgument('source');
        if (!is_dir($source)) {
            throw new BenchException(sprintf('no such directory: %s', $source));
        }

        $files = glob(rtrim($source, '/') . '/*.task') ?: [];
        if ($files === []) {
            throw new BenchException(sprintf('no .task files in %s', $source));
        }

        $dryRun = (bool)$input->getOption('dry-run');
        $force = (bool)$input->getOption('force');
        $written = 0;
        $skipped = 0;

        foreach ($files as $file) {
            $task = $this->parseTask($file);
            $family = self::FAMILY_MAP[$task['family']] ?? strtolower($task['family'] ?: 'imported');
            $id = $this->normaliseId(basename($file, '.task'));
            $destination = sprintf('%s/%s/%s.yaml', $this->bench->paths->cases(), $family, $id);

            if (is_file($destination) && !$force) {
                $this->io->writeln(sprintf(' <comment>skip</comment>  %s (exists — pass --force to overwrite)', $id));
                ++$skipped;
                continue;
            }

            $case = array_filter([
                'id' => $id,
                'title' => $this->deriveTitle($task['prompt']),
                'family' => $family,
                'notes' => 'Imported from ' . basename($file) . '. Review the check, and add a trap if this case can invite a confident wrong answer.',
                'prompt' => trim($task['prompt']) . "\n",
                'oracle' => $task['oracle'] !== '' ? trim($task['oracle']) . "\n" : null,
                'setup' => $task['setup'] !== '' ? trim($task['setup']) . "\n" : null,
                'expect' => $task['check'] !== '' ? ['script' => trim($task['check']) . "\n"] : null,
            ], static fn ($v): bool => $v !== null);

            if (!isset($case['expect'])) {
                $this->io->writeln(sprintf(' <error>skip</error>  %s has no check section — nothing to grade', $id));
                ++$skipped;
                continue;
            }

            $yaml = Yaml::dump($case, 4, 2, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK);
            if ($dryRun) {
                $this->io->writeln(sprintf(' <info>would write</info> %s', $destination));
            } else {
                Fs::write($destination, $yaml);
                $this->io->writeln(sprintf(' <info>write</info> %s', $destination));
            }
            ++$written;
        }

        $this->io->newLine();
        $this->io->success(sprintf('%d imported, %d skipped', $written, $skipped));
        if ($written > 0 && !$dryRun) {
            $this->io->note('Imported cases carry no traps and no judge rubrics — add them where the case invites a plausible wrong answer, then run `bench cases:validate`.');
        }

        return Command::SUCCESS;
    }

    /** @return array{family: string, grade: string, prompt: string, oracle: string, check: string, setup: string} */
    private function parseTask(string $file): array
    {
        $contents = Fs::read($file);
        $sections = ['prompt' => '', 'oracle' => '', 'check' => '', 'setup' => ''];
        $current = null;

        $family = '';
        $grade = '';
        foreach (explode("\n", $contents) as $line) {
            if (preg_match('/^--- (\w+) ---$/', trim($line), $m) === 1) {
                $current = $m[1];
                continue;
            }
            if ($current === null) {
                if (preg_match('/^family:\s*(\S+)/', $line, $m) === 1) {
                    $family = $m[1];
                }
                if (preg_match('/^grade:\s*(\S+)/', $line, $m) === 1) {
                    $grade = $m[1];
                }
                continue;
            }
            if (isset($sections[$current])) {
                $sections[$current] .= $line . "\n";
            }
        }

        return ['family' => $family, 'grade' => $grade, ...$sections];
    }

    private function normaliseId(string $name): string
    {
        // Drop the old family prefix: the directory carries that now.
        $name = preg_replace('/^f\d+-/i', '', $name) ?? $name;

        return Fs::slug($name);
    }

    private function deriveTitle(string $prompt): string
    {
        $firstLine = trim(strtok(trim($prompt), "\n") ?: '');

        return mb_substr(rtrim($firstLine, '?.'), 0, 80);
    }
}
