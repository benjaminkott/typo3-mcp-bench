<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Config;

/**
 * A directory of skills that an arm can carry.
 *
 * Skills are a first-class arm ingredient, not an appendix of the MCP server:
 * an installer usually ships both, and only a skills-without-MCP arm can say
 * which half of the gain is prompt engineering and which half is the tools.
 * Each harness places them where it looks for them — that mapping lives in the
 * adapter, not here.
 */
final readonly class SkillSetConfig
{
    /** @param list<string> $only restrict to these skill directory names; empty = all */
    public function __construct(
        public string $name,
        public string $source,
        public array $only = [],
        public ?string $versionRef = null,
        public ?string $description = null,
    ) {}

    public static function fromDefinition(string $name, Definition $def): self
    {
        $def->rejectUnknownKeys(['source', 'only', 'version_ref', 'description']);

        return new self(
            name: $name,
            source: $def->string('source'),
            only: $def->stringList('only'),
            versionRef: $def->stringOrNull('version_ref'),
            description: $def->stringOrNull('description'),
        );
    }
}
