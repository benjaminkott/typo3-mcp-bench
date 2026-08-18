<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Config;

/**
 * A model as the benchmark names it, decoupled from how a harness spells it.
 *
 * `harnesses` is a constraint, not a preference: the matrix expander drops
 * combinations a model cannot run under, so listing every harness in the matrix
 * never produces an invalid arm. `variant` (opencode) and `effort` (claude) are
 * the same idea under two names — reasoning budget — and each adapter passes
 * on the one its CLI understands.
 */
final readonly class ModelConfig
{
    /**
     * @param list<string>         $harnesses
     * @param array<string, mixed> $options harness-native model options, merged into the project config
     */
    public function __construct(
        public string $name,
        public string $id,
        public array $harnesses,
        public ?string $variant = null,
        public ?string $effort = null,
        public array $options = [],
        public ?string $description = null,
    ) {}

    public static function fromDefinition(string $name, Definition $def): self
    {
        $def->rejectUnknownKeys(['id', 'harness', 'harnesses', 'variant', 'effort', 'options', 'description']);
        $harnesses = $def->has('harnesses') ? $def->stringList('harnesses') : $def->stringList('harness');

        return new self(
            name: $name,
            id: $def->string('id', $name),
            harnesses: $harnesses,
            variant: $def->stringOrNull('variant'),
            effort: $def->stringOrNull('effort'),
            options: $def->map('options'),
            description: $def->stringOrNull('description'),
        );
    }

    public function runsOn(string $harness): bool
    {
        return $this->harnesses === [] || \in_array($harness, $this->harnesses, true);
    }
}
