<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Config;

use TYPO3\McpBench\Support\BenchException;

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

    /**
     * The axis value a command should default to when the user names none.
     *
     * The matrix comes first because it says what this experiment is actually
     * about; the full definition list is the fallback. A one-off inspection
     * should land on the same harness and target the sweep uses, or it reports
     * on a combination nobody is measuring.
     *
     * @param list<string> $axis
     * @param list<string> $defined
     */
    private static function first(array $axis, array $defined, string $what): string
    {
        return $axis[0] ?? $defined[0] ?? throw new BenchException(
            sprintf('no %s is defined — add one to bench.yaml', $what),
        );
    }

    /** @param list<string> $defined */
    public function firstTarget(array $defined): string
    {
        return self::first($this->targets, $defined, 'target');
    }

    /** @param list<string> $defined */
    public function firstHarness(array $defined): string
    {
        return self::first($this->harnesses, $defined, 'harness');
    }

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
