<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Harness;

/**
 * What a tool actually answered.
 *
 * Kept apart from ToolCall, and out of the ledger, because the two are read at
 * different moments. A ledger row is loaded in its hundreds to build a table;
 * a call's answer is read once, by someone asking why a particular run went the
 * way it did. Putting the text in the row would make every table pay for it.
 *
 * It is capped, because a single `grep` can return more than the rest of a run
 * put together and a measurement archive that grows without bound stops being
 * committable. What is cut is cut from the end and said so, since the beginning
 * of an answer is what tells a reader whether the tool understood the question.
 */
final readonly class ToolOutput
{
    private const LIMIT = 16384;

    public function __construct(
        public int $n,
        public string $name,
        public string $text,
        public bool $truncated = false,
    ) {}

    public static function of(int $n, string $name, string $text): self
    {
        if (\strlen($text) <= self::LIMIT) {
            return new self($n, $name, $text);
        }

        return new self($n, $name, substr($text, 0, self::LIMIT), true);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'n' => $this->n,
            'name' => $this->name,
            'output' => $this->text,
            'truncated' => $this->truncated,
        ];
    }
}
