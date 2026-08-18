<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Harness;

use TYPO3\McpBench\Config\InstallerConfig;
use TYPO3\McpBench\Config\McpServerConfig;
use TYPO3\McpBench\Config\SkillSetConfig;
use TYPO3\McpBench\Config\SubjectConfig;

/**
 * A provision with every name already resolved to its definition — what the
 * arm should be equipped with, in harness-neutral terms.
 *
 * The translation into `opencode.json` versus `.mcp.json`, into
 * `.agents/skills/` versus `.claude/skills/`, is the adapter's job. Keeping
 * that knowledge on one side of this boundary is what makes adding a harness a
 * self-contained piece of work.
 */
final readonly class ProvisionPlan
{
    /**
     * @param list<McpServerConfig> $mcpServers
     * @param list<SkillSetConfig>  $skillSets
     * @param array<string, string> $instructions destination path => source file
     */
    public function __construct(
        public string $provisionName,
        public ?SubjectConfig $subject = null,
        public array $mcpServers = [],
        public array $skillSets = [],
        public array $instructions = [],
        public ?InstallerConfig $installer = null,
    ) {}

    public function isEmpty(): bool
    {
        return $this->subject === null && $this->mcpServers === [] && $this->skillSets === []
            && $this->instructions === [] && $this->installer === null;
    }

    /** @return list<string> */
    public function mcpServerNames(): array
    {
        return array_map(static fn (McpServerConfig $s): string => $s->name, $this->mcpServers);
    }
}
