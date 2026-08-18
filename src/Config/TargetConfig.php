<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Config;

/**
 * The system under test — the project an agent is turned loose in.
 *
 * `driver` selects the implementation that knows how to build, reset and
 * inspect it. Two drivers exist: `ddev-typo3` builds a real TYPO3 install with
 * a database snapshot to reset from, and `directory` points at a prepared
 * working copy for cases that need no live system.
 */
final readonly class TargetConfig
{
    /** @param array<string, mixed> $options driver-specific settings */
    public function __construct(
        public string $name,
        public string $driver,
        public array $options = [],
        public ?string $description = null,
    ) {}

    public static function fromDefinition(string $name, Definition $def): self
    {
        $def->rejectUnknownKeys(['driver', 'options', 'description']);

        return new self(
            name: $name,
            driver: $def->string('driver'),
            options: $def->map('options'),
            description: $def->stringOrNull('description'),
        );
    }
}
