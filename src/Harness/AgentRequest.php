<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Harness;

use TYPO3\McpBench\Config\Arm;
use TYPO3\McpBench\Sandbox\Sandbox;

/**
 * Everything an adapter needs to start one agent run.
 *
 * `attachedServers` is read back from the provisioned workspace rather than
 * taken from the arm's plan. For a provision that runs the package's own
 * installer there is no plan to read: the server names are whatever the
 * installer chose, and a parser guessing them from tool-name spelling would
 * mis-attribute every MCP call in the tuning ledger.
 */
final readonly class AgentRequest
{
    /** @param list<string> $attachedServers */
    public function __construct(
        public Arm $arm,
        public string $prompt,
        public string $workspace,
        public Sandbox $sandbox,
        public int $timeoutSeconds,
        public string $streamFile,
        public string $stderrFile,
        public ?float $maxUsd = null,
        public array $attachedServers = [],
        public ?int $idleTimeoutSeconds = null,
    ) {}
}
