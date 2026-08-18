<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Cases;

use TYPO3\McpBench\Support\BenchException;

/**
 * How a case decides whether an answer is right.
 *
 * Three layers, all optional, all conjunctive — every layer a case defines must
 * pass. Declarative assertions cover lookup questions without anyone writing
 * code; a script check inspects the live installation, because "I added the
 * field" is worth nothing if TYPO3 never picked it up; and a judge rubric
 * handles the diagnosis cases where neither can reach.
 *
 * A case with no layer at all is refused by the validator: an ungraded case
 * costs money and reports nothing.
 */
final readonly class Expectation
{
    /**
     * @param list<string>       $contains    all of these substrings, case-insensitively
     * @param list<string>       $matches     all of these PCRE patterns
     * @param list<string>       $notContains none of these substrings
     * @param list<list<string>> $anyOf       each group: at least one member must appear
     */
    public function __construct(
        public array $contains = [],
        public array $matches = [],
        public array $notContains = [],
        public array $anyOf = [],
        public ?Script $script = null,
        public ?string $judgeRubric = null,
    ) {}

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data, string $context): self
    {
        $unknown = array_diff(array_keys($data), ['contains', 'matches', 'not_contains', 'any_of', 'script', 'judge']);
        if ($unknown !== []) {
            throw new BenchException(sprintf('%s: unknown expect key(s): %s', $context, implode(', ', $unknown)));
        }

        $anyOf = [];
        foreach ($data['any_of'] ?? [] as $group) {
            $anyOf[] = array_values(array_map(strval(...), (array)$group));
        }

        $judge = $data['judge'] ?? null;
        $rubric = \is_string($judge) ? $judge : (\is_array($judge) && \is_string($judge['rubric'] ?? null) ? $judge['rubric'] : null);

        return new self(
            contains: self::strings($data['contains'] ?? []),
            matches: self::strings($data['matches'] ?? []),
            notContains: self::strings($data['not_contains'] ?? []),
            anyOf: $anyOf,
            script: Script::fromValue($data['script'] ?? null),
            judgeRubric: $rubric,
        );
    }

    public function isEmpty(): bool
    {
        return $this->contains === [] && $this->matches === [] && $this->notContains === []
            && $this->anyOf === [] && $this->script === null && $this->judgeRubric === null;
    }

    public function hasDeterministicChecks(): bool
    {
        return $this->contains !== [] || $this->matches !== [] || $this->notContains !== []
            || $this->anyOf !== [] || $this->script !== null;
    }

    /**
     * @param mixed $value
     *
     * @return list<string>
     */
    private static function strings(mixed $value): array
    {
        if (\is_string($value)) {
            return [$value];
        }

        return array_values(array_map(strval(...), (array)$value));
    }
}
