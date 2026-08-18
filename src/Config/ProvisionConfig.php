<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Config;

/**
 * What an arm is equipped with — the variable under test.
 *
 * Four independent ingredients, any combination of which is a legitimate arm:
 * MCP servers, skill sets, instruction files, and `installer` (run the real
 * install command and measure whatever it produces). The control arm is simply
 * a provision with all four empty, which is why it needs no special casing
 * anywhere in the runner.
 */
final readonly class ProvisionConfig
{
    /**
     * @param list<string>          $mcp          names from the `mcp:` section
     * @param list<string>          $skills       names from the `skills:` section
     * @param array<string, string> $instructions destination path => source file
     */
    public function __construct(
        public string $name,
        public array $mcp = [],
        public array $skills = [],
        public array $instructions = [],
        public ?InstallerConfig $installer = null,
        public ?string $description = null,
    ) {}

    public static function fromDefinition(string $name, Definition $def): self
    {
        $def->rejectUnknownKeys(['mcp', 'skills', 'instructions', 'installer', 'description']);

        return new self(
            name: $name,
            mcp: $def->stringList('mcp'),
            skills: $def->stringList('skills'),
            instructions: $def->stringMap('instructions'),
            installer: $def->has('installer') ? InstallerConfig::fromDefinition($def->child('installer')) : null,
            description: $def->stringOrNull('description'),
        );
    }

    /** The floor: an agent with nothing but its built-in tools. */
    public function isControl(): bool
    {
        return $this->mcp === [] && $this->skills === [] && $this->instructions === [] && $this->installer === null;
    }
}
