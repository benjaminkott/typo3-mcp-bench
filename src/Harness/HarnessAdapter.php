<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Harness;

use TYPO3\McpBench\Config\HarnessConfig;
use TYPO3\McpBench\Sandbox\Sandbox;

/**
 * The contract every agent CLI is reduced to.
 *
 * Four responsibilities, deliberately separated: say whether the tool is usable
 * at all, remove the artefacts of the previous arm, write the ones this arm
 * needs, and run a prompt while normalising whatever the CLI emits into
 * {@see AgentResult}.
 *
 * `artefactPaths()` is what makes arm switching trustworthy — an adapter
 * declares everything it owns, and the runner removes exactly that before every
 * run, so a control arm can never inherit the previous arm's MCP entry.
 */
interface HarnessAdapter
{
    /** The `adapter:` key that selects this implementation. */
    public function name(): string;

    /**
     * Why this harness cannot be used right now, or null when it can.
     * Checked once per sweep, before anything is spent.
     */
    public function unavailableReason(HarnessConfig $harness): ?string;

    /**
     * Workspace-relative paths this adapter creates. Removed before each run so
     * one arm can never inherit another's configuration.
     *
     * @return list<string>
     */
    public function artefactPaths(): array;

    /**
     * Writes the harness-native configuration for this provision into the
     * workspace.
     *
     * @return list<string> the artefacts actually written, for verification
     */
    public function provision(ProvisionPlan $plan, HarnessConfig $harness, string $workspace): array;

    /**
     * Runs one prompt and normalises the harness's output.
     *
     * Must not throw for an unsuccessful run: a timeout or a non-zero exit is a
     * recorded measurement, not an exception.
     */
    public function invoke(AgentRequest $request, HarnessConfig $harness): AgentResult;

    /**
     * The MCP server names this harness reports as attached, read back from the
     * workspace configuration. Used by the preflight to prove an arm is really
     * equipped the way its name claims.
     *
     * @return list<string>
     */
    public function attachedMcpServers(string $workspace, Sandbox $sandbox, HarnessConfig $harness): array;

    /**
     * Whether this CLI reads instruction files from directories above the
     * workspace.
     *
     * It decides whether a target may live inside this repository at all.
     * `AGENTS.md` and `CLAUDE.md` are handed to an agent as if a colleague had
     * written them for the project, and this repository's own conventions
     * describe the experiment in plain words — including that the fixture is a
     * fiction. A CLI that stops at the project root cannot see them; one that
     * walks to the filesystem root can, and the preflight refuses that
     * combination rather than measuring an agent that was told what it is.
     */
    public function readsInstructionsAboveWorkspace(): bool;
}
