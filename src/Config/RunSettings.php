<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Config;

/**
 * Sweep-wide knobs.
 *
 * `reps` defaults to 5 because one run per arm is noise — agent runs have a
 * long right tail and a single sample cannot distinguish a better tool from a
 * luckier sampling seed. Concurrency is per target: state reset restores a
 * shared database, so runs against one target are always serialised, while
 * separate targets are free to proceed in parallel.
 */
final readonly class RunSettings
{
    /** @param list<string> $cases glob patterns; empty = every case */
    public function __construct(
        public int $reps = 5,
        public int $timeoutSeconds = 480,
        public array $cases = [],
        public int $targetConcurrency = 1,
        public ?float $maxUsdPerRun = null,
    ) {}

    public static function fromDefinition(Definition $def): self
    {
        $def->rejectUnknownKeys(['reps', 'timeout', 'cases', 'target_concurrency', 'max_usd_per_run']);
        $maxUsd = $def->data['max_usd_per_run'] ?? null;

        return new self(
            reps: $def->int('reps', 5),
            timeoutSeconds: $def->int('timeout', 480),
            cases: $def->stringList('cases'),
            targetConcurrency: $def->int('target_concurrency', 1),
            maxUsdPerRun: \is_numeric($maxUsd) ? (float)$maxUsd : null,
        );
    }
}
