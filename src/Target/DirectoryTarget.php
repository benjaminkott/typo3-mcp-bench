<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Target;

use TYPO3\McpBench\Config\Definition;
use TYPO3\McpBench\Sandbox\ProcessResult;
use TYPO3\McpBench\Sandbox\ProcessRunner;
use TYPO3\McpBench\Support\BenchException;
use TYPO3\McpBench\Support\Fs;
use TYPO3\McpBench\Support\Paths;

/**
 * A plain directory under git, with no services behind it.
 *
 * The right target for cases that only read code — and the fastest way to
 * prove the runner, the grading and the report work end to end before anyone
 * waits five minutes for a TYPO3 install. Reset is `git checkout` plus `git
 * clean`, which is exactly enough when there is no database to restore.
 */
final readonly class DirectoryTarget implements Target
{
    private string $workspace;

    public function __construct(
        private string $name,
        Definition $options,
        Paths $paths,
        private ProcessRunner $runner,
    ) {
        $options->rejectUnknownKeys(['path', 'seed']);
        $this->workspace = $paths->targetPath(
            sprintf('targets.%s.options.path', $name),
            $options->string('path', $name),
        );
    }

    public function name(): string
    {
        return $this->name;
    }

    public function workspace(): string
    {
        return $this->workspace;
    }

    public function unavailableReason(): ?string
    {
        if (!is_dir($this->workspace)) {
            return sprintf('no directory at %s — run `bench target:setup %s`', $this->workspace, $this->name);
        }
        if (!is_dir($this->workspace . '/.git')) {
            return sprintf('%s is not a git repository, so runs cannot be reset between repetitions', $this->workspace);
        }
        if (!$this->runner->run(['git', 'rev-parse', 'HEAD'], $this->workspace, ['PATH' => getenv('PATH') ?: ''], 15)->isSuccessful()) {
            return sprintf('%s has no baseline commit to reset to — run `bench target:setup %s`', $this->workspace, $this->name);
        }

        return null;
    }

    public function setup(bool $recreate, \Closure $progress): void
    {
        if ($recreate) {
            Fs::remove($this->workspace);
        }
        Fs::ensureDirectory($this->workspace);

        if (!is_dir($this->workspace . '/.git')) {
            $progress('initialising git for per-run reset');
            $this->git(['init', '-q']);
        }
        $this->commitBaseline($progress);
    }

    /** @param list<string> $names */
    public function prepareSubjects(array $names, \Closure $progress): void
    {
        if ($names === []) {
            return;
        }

        throw new BenchException(sprintf(
            'target "%s" is a plain directory and cannot install a package — subjects need a target that'
            . ' can run Composer. Use a ddev-typo3 target, or a provision that names no subject.',
            $this->name,
        ));
    }

    /**
     * No master, so nothing to compare against. Reported as "nothing observed"
     * rather than guessed at: this driver exists to prove the plumbing in
     * seconds, not to measure a package.
     *
     * @return list<string>
     */
    public function changesSinceReset(?string $subject = null): array
    {
        return [];
    }

    /** No history worth keeping: this target exists to prove the pipeline, not to hold a project. */
    public function markState(): void {}

    public function diffSinceMark(): ?string
    {
        return null;
    }

    public function reset(?string $subject = null): void
    {
        // `reset --hard` rather than `checkout -- .`: it restores the index
        // as well, and it works on a workspace that tracks no files yet, where
        // checkout fails with "pathspec did not match".
        $reset = $this->git(['reset', '--hard', '-q', 'HEAD']);
        if (!$reset->isSuccessful()) {
            throw new BenchException(sprintf(
                "could not reset %s: %s\n  Run `bench target:setup %s` to record a baseline commit.",
                $this->workspace,
                trim($reset->stderr) ?: 'git reset failed',
                $this->name,
            ));
        }
        $this->git(['clean', '-qfd']);
    }

    public function exec(string $shell, array $env = [], int $timeoutSeconds = 120): ProcessResult
    {
        return $this->execHost($shell, $env, $timeoutSeconds);
    }

    public function execHost(string $shell, array $env = [], int $timeoutSeconds = 120): ProcessResult
    {
        return $this->runner->run(
            ['bash', '-c', $shell],
            $this->workspace,
            [...['PATH' => getenv('PATH') ?: '', 'HOME' => getenv('HOME') ?: ''], ...$env],
            $timeoutSeconds,
        );
    }

    public function describe(): array
    {
        $head = $this->runner->run(['git', 'rev-parse', 'HEAD'], $this->workspace, ['PATH' => getenv('PATH') ?: ''], 15);

        return [
            'driver' => 'directory',
            'workspace' => $this->workspace,
            'revision' => $head->isSuccessful() ? trim($head->stdout) : null,
        ];
    }

    private function commitBaseline(\Closure $progress): void
    {
        $progress('recording the clean baseline commit');
        $this->git(['add', '-A']);
        // --allow-empty matters: an empty target directory otherwise leaves the
        // repository with no HEAD at all, and every later `git checkout` fails
        // silently — a reset that quietly does nothing is worse than one that
        // refuses.
        $result = $this->runner->run(
            [
                'git', '-c', 'user.email=bench@local', '-c', 'user.name=bench',
                'commit', '--allow-empty', '-qm', 'bench: clean baseline',
            ],
            $this->workspace,
            ['PATH' => getenv('PATH') ?: ''],
            60,
        );
        if (!$result->isSuccessful()) {
            throw new BenchException(sprintf('could not create the baseline commit: %s', trim($result->stderr)));
        }
    }

    /** @param list<string> $args */
    private function git(array $args): ProcessResult
    {
        return $this->runner->run(['git', ...$args], $this->workspace, ['PATH' => getenv('PATH') ?: ''], 60);
    }
}
