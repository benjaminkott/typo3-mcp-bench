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

    /**
     * Restores the pristine state recorded at setup time.
     *
     * `$subject` names the tool under test whose master to restore, or null for
     * the one with nothing installed. The distinction is what lets the control
     * arm start from a workspace where the subject was never present, instead
     * of one where it is merely switched off.
     */
    public function reset(?string $subject = null): void;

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
     * Installs the named tools and records a master for each.
     *
     * Separate from {@see setup()} because the two decay at different rates.
     * The target is a TYPO3 install and changes when TYPO3 does; a subject is a
     * package under active development and changes weekly. Adding a tool, or
     * moving one to a new release, should cost one Composer install — not a
     * rebuild of everything the other tools' masters were made from.
     *
     * @param list<string> $names
     */
    public function prepareSubjects(array $names, \Closure $progress): void;

    /**
     * Workspace-relative paths that differ from the master this workspace was
     * copied from.
     *
     * This is how the benchmark learns what a tool provides without being told.
     * A package's install command writes MCP configuration, agent instructions,
     * skills, guideline files — the set differs per package and changes with
     * every release, and a hand-maintained list of it stops describing the
     * package and starts describing the transcription. Since every run starts
     * as an exact copy, the difference afterwards *is* the answer.
     *
     * @return list<string>
     */
    public function changesSinceReset(?string $subject = null): array;

    /**
     * Marks the current state as the one an agent is about to be shown, and
     * returns the patch of everything changed since that mark.
     *
     * Called twice around an invocation: once to set the mark, once to read the
     * result. A list of changed paths says a file was touched; only the patch
     * says whether the change was right, which is the whole question for a
     * code-change case.
     *
     * Setting the mark is also the honest state to hand an agent. Provisioning
     * writes agent configuration into the workspace, and leaving it uncommitted
     * puts the benchmark's own files in front of anything that runs
     * `git status`.
     *
     * Returns null when the target keeps no history to diff against.
     */
    public function markState(): void;

    public function diffSinceMark(): ?string;

    /**
     * Facts worth stamping into a run manifest — versions, revisions, anything
     * that would otherwise make two runs look comparable when they are not.
     *
     * @return array<string, mixed>
     */
    public function describe(): array;
}
