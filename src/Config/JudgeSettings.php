<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Config;

/**
 * The model that grades what a checker cannot.
 *
 * It runs from a neutral working directory with no provision applied: grading
 * with the tools under test would make the benchmark its own oracle.
 */
final readonly class JudgeSettings
{
    public function __construct(
        public bool $enabled = true,
        public ?string $model = null,
        public ?string $harness = null,
        public int $timeoutSeconds = 240,
    ) {}

    public static function fromDefinition(Definition $def): self
    {
        $def->rejectUnknownKeys(['enabled', 'model', 'harness', 'timeout']);

        return new self(
            enabled: $def->bool('enabled', true),
            model: $def->stringOrNull('model'),
            harness: $def->stringOrNull('harness'),
            timeoutSeconds: $def->int('timeout', 240),
        );
    }
}
