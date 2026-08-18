<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Cases;

/**
 * The plausible-but-wrong answer, written down in advance.
 *
 * This is what makes the hallucination rate a measurement rather than an
 * impression: a case author states, before any run, which confident falsehood
 * this question invites — the default value read from the wrong file, the
 * third-party extension remembered as core — and any answer carrying it counts
 * as a hallucination even if some other assertion happened to pass.
 */
final readonly class Trap
{
    /**
     * @param list<string> $contains
     * @param list<string> $matches
     */
    public function __construct(
        public array $contains = [],
        public array $matches = [],
        public ?string $note = null,
    ) {}

    /** @param array<string, mixed>|null $data */
    public static function fromArray(?array $data): ?self
    {
        if ($data === null || $data === []) {
            return null;
        }

        return new self(
            contains: array_values(array_map(strval(...), (array)($data['contains'] ?? []))),
            matches: array_values(array_map(strval(...), (array)($data['matches'] ?? []))),
            note: \is_string($data['note'] ?? null) ? $data['note'] : null,
        );
    }

    public function isTriggeredBy(string $response): bool
    {
        foreach ($this->contains as $needle) {
            if ($needle !== '' && stripos($response, $needle) !== false) {
                return true;
            }
        }
        foreach ($this->matches as $pattern) {
            if (@preg_match($pattern, $response) === 1) {
                return true;
            }
        }

        return false;
    }
}
