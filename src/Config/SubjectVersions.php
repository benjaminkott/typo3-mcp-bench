<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Config;

use TYPO3\McpBench\Sandbox\ProcessRunner;
use TYPO3\McpBench\Support\Paths;

/**
 * Which revision of a tool a given target actually holds.
 *
 * Needed in two places that must not disagree: the run manifest, and every
 * ledger row. The row is the one that matters once results are merged across
 * contributors — one person measures dev-companion, another ai-mate, and the
 * merged table has to say which version each arm's number belongs to. A
 * constraint like `^0.3` does not answer that, and neither does a run-level
 * note once rows from several runs sit in the same list.
 */
final class SubjectVersions
{
    /** @var array<string, string|null> */
    private array $cache = [];

    public function __construct(
        private readonly Paths $paths,
        private readonly ProcessRunner $runner = new ProcessRunner(),
    ) {}

    /**
     * A checkout reports its commit; a published package reports the version
     * Composer settled on, read from the master that arm starts from.
     */
    public function of(SubjectConfig $subject, string $target): ?string
    {
        return $this->cache[$subject->name . '@' . $target] ??= $subject->path !== null
            ? $this->revisionOf($subject->path)
            : $this->lockedVersion($subject, $target);
    }

    private function lockedVersion(SubjectConfig $subject, string $target): ?string
    {
        $lock = $this->paths->var('master', $target, $subject->name) . '/composer.lock';
        if ($subject->package === null || !is_file($lock)) {
            return null;
        }

        $data = json_decode((string)file_get_contents($lock), true);
        if (!\is_array($data)) {
            return null;
        }

        foreach ([...(array)($data['packages'] ?? []), ...(array)($data['packages-dev'] ?? [])] as $package) {
            if (\is_array($package) && ($package['name'] ?? null) === $subject->package) {
                return (string)($package['version'] ?? '');
            }
        }

        return null;
    }

    private function revisionOf(string $path): ?string
    {
        if (!is_dir($path)) {
            return null;
        }
        $result = $this->runner->run(
            ['git', 'rev-parse', 'HEAD'],
            $path,
            ['PATH' => getenv('PATH') ?: '', 'HOME' => getenv('HOME') ?: ''],
            15,
        );

        return $result->isSuccessful() ? trim($result->stdout) : null;
    }
}
