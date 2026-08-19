<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Config;

/**
 * A named set of questions.
 *
 * The suite is the thing that exists; a run is one contributor's coverage of
 * it. One person measures the baseline and a tool, another measures a second
 * tool a fortnight later, and their rows belong in the same table because they
 * answered the same suite — which is exactly what the fingerprint decides.
 *
 * Naming it is what makes that legible. "Did you run the full suite" is a
 * question somebody can answer; "is your digest 9995e9ba" is not, and a reader
 * comparing two tables should not have to compare hashes to find out what they
 * are looking at.
 *
 * The name is a label and never an identity. Comparability is decided by
 * hashing the case files, the fixture and the target, so a suite whose case
 * list is edited keeps its name and gets a new fingerprint — which is correct,
 * because the questions changed.
 */
final readonly class SuiteConfig
{
    /** @param list<string> $cases ids, families, tags or globs; empty selects every case */
    public function __construct(
        public string $name,
        public array $cases = [],
        public ?string $description = null,
    ) {}

    public static function fromDefinition(string $name, Definition $def): self
    {
        $def->rejectUnknownKeys(['cases', 'description']);

        return new self(
            name: $name,
            cases: $def->stringList('cases'),
            description: $def->stringOrNull('description'),
        );
    }
}
