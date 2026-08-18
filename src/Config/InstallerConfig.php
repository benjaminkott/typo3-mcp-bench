<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Config;

/**
 * Provision by running the real install command instead of reconstructing its
 * output.
 *
 * The distinction matters: a hand-written MCP entry measures the tools, while
 * the installer measures what a user actually gets — including skills, agent
 * instructions and any default the installer picks. `${harness}` in the command
 * is substituted with the arm's harness so `--agent=${harness}` works across
 * the matrix.
 */
final readonly class InstallerConfig
{
    /**
     * @param list<string>          $command
     * @param list<string>          $artefacts paths that must exist afterwards, relative to the workspace
     * @param array<string, string> $env
     */
    public function __construct(
        public array $command,
        public bool $inTarget = true,
        public array $artefacts = [],
        public array $env = [],
    ) {}

    public static function fromDefinition(Definition $def): self
    {
        $def->rejectUnknownKeys(['command', 'in_target', 'artefacts', 'env']);

        return new self(
            command: $def->stringList('command'),
            inTarget: $def->bool('in_target', true),
            artefacts: $def->stringList('artefacts'),
            env: $def->stringMap('env'),
        );
    }
}
