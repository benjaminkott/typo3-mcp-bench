<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Config;

use TYPO3\McpBench\Sandbox\ProcessRunner;
use TYPO3\McpBench\Support\BenchException;
use TYPO3\McpBench\Support\Fs;
use TYPO3\McpBench\Support\Paths;

/**
 * Turns a `git:` subject into a checkout on disk.
 *
 * A subject sourced from a repository is materialised into `var/checkouts/` and
 * from there is a `path:` subject like any other: mounted read-only into the
 * container, added as a Composer path repository, and stamped into the manifest
 * by its commit. One code path downstream, and the network is touched here and
 * nowhere else.
 *
 * The reason this exists at all is that results are submitted by several people.
 * A subject pointing at a directory on one machine cannot be run by anyone else,
 * and a number produced from it cannot be reproduced by the person reading it.
 * A repository and a ref can.
 */
final readonly class SubjectCheckouts
{
    public function __construct(
        private Paths $paths,
        private ProcessRunner $runner = new ProcessRunner(),
    ) {}

    /** Where a repository-sourced subject lives once it has been fetched. */
    public function directoryFor(string $subject): string
    {
        return $this->paths->var('checkouts', Fs::slug($subject));
    }

    /**
     * Clones or updates every subject that needs it, and leaves each at its ref.
     *
     * Safe to run repeatedly: an existing checkout is fetched rather than
     * re-cloned, so a sweep after a target rebuild costs a fetch and not a
     * download.
     *
     * @param list<SubjectConfig> $subjects
     */
    public function ensure(array $subjects, \Closure $progress): void
    {
        foreach ($subjects as $subject) {
            if (!$subject->needsCheckout()) {
                continue;
            }
            $directory = $this->directoryFor($subject->name);

            if (!is_dir($directory . '/.git')) {
                $progress(sprintf('cloning %s for subject %s', (string)$subject->git, $subject->name));
                Fs::ensureDirectory(\dirname($directory));
                Fs::remove($directory);
                $this->git(['clone', '--quiet', (string)$subject->git, $directory], $this->paths->root, $subject);
            } else {
                $progress(sprintf('fetching %s', $subject->name));
                $this->git(['fetch', '--quiet', '--tags', 'origin'], $directory, $subject);
            }

            // A ref is checked out detached on purpose: the checkout is a
            // read-only input to a measurement, and a branch that moves under a
            // running sweep would make two of its runs disagree about what they
            // measured.
            $ref = $subject->ref ?? $this->defaultBranch($directory, $subject);
            $this->git(['checkout', '--quiet', '--detach', $ref], $directory, $subject);

            $progress(sprintf('%s at %s', $subject->name, $this->describe($directory)));
        }
    }

    private function defaultBranch(string $directory, SubjectConfig $subject): string
    {
        $result = $this->runner->run(
            ['git', 'symbolic-ref', '--short', 'refs/remotes/origin/HEAD'],
            $directory,
            $this->env(),
            60,
        );

        return $result->isSuccessful() && trim($result->stdout) !== ''
            ? trim($result->stdout)
            : 'origin/HEAD';
    }

    private function describe(string $directory): string
    {
        $result = $this->runner->run(['git', 'rev-parse', '--short', 'HEAD'], $directory, $this->env(), 30);

        return $result->isSuccessful() ? trim($result->stdout) : 'unknown';
    }

    /** @param list<string> $args */
    private function git(array $args, string $cwd, SubjectConfig $subject): void
    {
        $result = $this->runner->run(['git', ...$args], $cwd, $this->env(), 900);
        if (!$result->isSuccessful()) {
            throw new BenchException(sprintf(
                "subject %s: git %s failed\n%s",
                $subject->name,
                implode(' ', $args),
                trim(substr($result->stderr ?: $result->stdout, -1000)),
            ));
        }
    }

    /** @return array<string, string> */
    private function env(): array
    {
        return [
            'PATH' => getenv('PATH') ?: '',
            'HOME' => getenv('HOME') ?: '',
            // Nothing here may stop and ask: a sweep started in the background
            // would hang on a credential prompt rather than fail.
            'GIT_TERMINAL_PROMPT' => '0',
        ];
    }
}
