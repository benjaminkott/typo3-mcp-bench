<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Config;

/**
 * The axes of the experiment. Their cross product is the arm list.
 *
 * An empty axis means "everything defined", so a matrix that only pins
 * `provision` still runs across every harness and model the file declares —
 * useful while exploring, and easy to narrow once the question is sharp.
 */
final readonly class MatrixConfig
{
    /**
     * @param list<string>        $harnesses
     * @param list<string>        $models
     * @param list<string>        $provisions
     * @param list<string>        $targets
     * @param list<array<string>> $exclude combinations to drop, e.g. [{harness: claude, provision: shipped}]
     */
    public function __construct(
        public array $harnesses = [],
        public array $models = [],
        public array $provisions = [],
        public array $targets = [],
        public array $exclude = [],
    ) {}

    public static function fromDefinition(Definition $def): self
    {
        $def->rejectUnknownKeys(['harness', 'model', 'provision', 'target', 'exclude']);

        $exclude = [];
        foreach ($def->map('exclude') as $index => $entry) {
            $child = Definition::of(sprintf('%s.exclude[%s]', $def->path, (string)$index), $entry);
            $child->rejectUnknownKeys(['harness', 'model', 'provision', 'target']);
            $exclude[] = array_map(strval(...), $child->data);
        }

        return new self(
            harnesses: $def->stringList('harness'),
            models: $def->stringList('model'),
            provisions: $def->stringList('provision'),
            targets: $def->stringList('target'),
            exclude: $exclude,
        );
    }
}
