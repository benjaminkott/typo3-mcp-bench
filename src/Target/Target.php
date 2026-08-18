<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Target;

use TYPO3\McpBench\Sandbox\ProcessResult;

/**
 * The system under test.
 *
 * A target owns three things the runner depends on and cannot fake: a workspace
 * the agent is turned loose in, a way to return that workspace to a known state
 * between runs, and an execution context for the case's own oracle and check
 * scripts.
 *
 * `reset()` is what makes repetitions comparable. A code-change case that adds
 * a database column has to leave no trace, or the next repetition measures a
 * different question — so reset is required to restore both the working tree
 * and any live state, and a target that cannot must say so rather than pretend.
 */
interface Target
{
    public function name(): string;

    /** The directory the agent runs in. Always inside the repository. */
    public function workspace(): string;

    /** Why this target cannot be used right now, or null when it is ready. */
    public function unavailableReason(): ?string;

    /** Builds the target from scratch. Expensive; run once, not per sweep. */
    public function setup(bool $recreate, \Closure $progress): void;

    /** Restores the pristine state recorded at setup time. */
    public function reset(): void;

    /**
     * Runs a shell snippet in the target's own execution context — inside the
     * container for a containerised target — with the workspace as cwd.
     *
     * @param array<string, string> $env
     */
    public function exec(string $shell, array $env = [], int $timeoutSeconds = 120): ProcessResult;

    /**
     * Runs a shell snippet on the host with the workspace as cwd. Case oracles
     * use this: they must see what the agent saw.
     *
     * @param array<string, string> $env
     */
    public function execHost(string $shell, array $env = [], int $timeoutSeconds = 120): ProcessResult;

    /**
     * Facts worth stamping into a run manifest — versions, revisions, anything
     * that would otherwise make two runs look comparable when they are not.
     *
     * @return array<string, mixed>
     */
    public function describe(): array;
}
