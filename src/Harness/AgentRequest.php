<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Harness;

use TYPO3\McpBench\Config\Arm;
use TYPO3\McpBench\Sandbox\Sandbox;

/** Everything an adapter needs to start one agent run. */
final readonly class AgentRequest
{
    public function __construct(
        public Arm $arm,
        public string $prompt,
        public string $workspace,
        public Sandbox $sandbox,
        public int $timeoutSeconds,
        public string $streamFile,
        public string $stderrFile,
        public ?float $maxUsd = null,
    ) {}
}
