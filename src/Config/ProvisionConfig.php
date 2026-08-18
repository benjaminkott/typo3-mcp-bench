<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Config;

/**
 * What an arm is equipped with — the variable under test.
 *
 * The normal way to write one is `subject:` — name a tool from the `subjects:`
 * section and the benchmark installs it the way its author intended and
 * observes what that produced. That is what a user gets, and it cannot drift
 * out of agreement with the package the way a transcription can.
 *
 * The declarative ingredients — `mcp`, `skills`, `instructions` — remain for
 * dissection arms, where the question is which half of a gain comes from the
 * tools and which from the prompts. They are reconstructions, and worth reading
 * as such.
 *
 * The control arm is simply a provision with everything empty, which is why it
 * needs no special casing anywhere in the runner.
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
        public ?string $subject = null,
        public array $mcp = [],
        public array $skills = [],
        public array $instructions = [],
        public ?InstallerConfig $installer = null,
        public ?string $description = null,
    ) {}

    public static function fromDefinition(string $name, Definition $def): self
    {
        $def->rejectUnknownKeys(['subject', 'mcp', 'skills', 'instructions', 'installer', 'description']);

        return new self(
            name: $name,
            subject: $def->stringOrNull('subject'),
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
        return $this->subject === null && $this->mcp === [] && $this->skills === []
            && $this->instructions === [] && $this->installer === null;
    }
}
