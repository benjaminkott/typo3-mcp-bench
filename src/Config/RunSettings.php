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
 *
 * `retries` applies to infrastructure failures only — a timed-out or crashed
 * invocation, never a wrong answer. A hung request is noise from the provider,
 * and retrying it recovers a data point that would otherwise be lost; retrying
 * a wrong answer would be sampling until the result is flattering.
 */
final readonly class RunSettings
{
    public function __construct(
        public int $reps = 5,
        public int $timeoutSeconds = 480,
        /** The suite a plain `bench run` asks. Named, so a manifest can say what it measured. */
        public string $suite = 'full',
        public int $targetConcurrency = 1,
        public ?float $maxUsdPerRun = null,
        public int $retries = 1,
        public int $idleTimeoutSeconds = 120,
    ) {}

    public static function fromDefinition(Definition $def): self
    {
        $def->rejectUnknownKeys(['reps', 'timeout', 'suite', 'target_concurrency', 'max_usd_per_run', 'retries', 'idle_timeout']);
        $maxUsd = $def->data['max_usd_per_run'] ?? null;

        return new self(
            reps: $def->int('reps', 5),
            timeoutSeconds: $def->int('timeout', 480),
            suite: $def->string('suite', 'full'),
            targetConcurrency: $def->int('target_concurrency', 1),
            maxUsdPerRun: \is_numeric($maxUsd) ? (float)$maxUsd : null,
            retries: $def->int('retries', 1),
            idleTimeoutSeconds: $def->int('idle_timeout', 120),
        );
    }
}
