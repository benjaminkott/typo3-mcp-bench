<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Provision;

/**
 * Proof that an arm is equipped the way its name claims.
 *
 * A silently failed install turns arm "full" into arm "control" and produces a
 * null result that reads as a real finding — the most expensive way this
 * benchmark can lie. So provisioning reports what it actually wrote and which
 * servers the harness configuration ends up naming, and the runner refuses to
 * spend a model call when those disagree with the plan.
 */
final readonly class ProvisionOutcome
{
    /**
     * @param list<string> $artefacts       workspace-relative paths the provision declared
     * @param list<string> $attachedServers MCP servers the harness config names
     * @param list<string> $problems        why this arm is not what it claims to be
     * @param list<string> $footprint       every workspace path provisioning actually changed
     */
    public function __construct(
        public array $artefacts = [],
        public array $attachedServers = [],
        public array $problems = [],
        public array $footprint = [],
    ) {}

    public function isValid(): bool
    {
        return $this->problems === [];
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'artefacts' => $this->artefacts,
            'attached_servers' => $this->attachedServers,
            'problems' => $this->problems,
            'footprint' => $this->footprint,
        ];
    }
}
