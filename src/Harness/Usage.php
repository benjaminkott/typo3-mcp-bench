<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Harness;

/**
 * Token and cost accounting, normalised across harnesses.
 *
 * Cache reads and writes are tracked separately but always reported alongside
 * plain input tokens, because a harness with a warm cache reports near-zero
 * `input` and would otherwise look dramatically cheaper in context terms than
 * the identical request on a cold one.
 */
final readonly class Usage
{
    public function __construct(
        public int $inputTokens = 0,
        public int $outputTokens = 0,
        public int $cacheReadTokens = 0,
        public int $cacheWriteTokens = 0,
        public float $costUsd = 0.0,
    ) {}

    /** Everything the model had to read for this run. */
    public function totalInputTokens(): int
    {
        return $this->inputTokens + $this->cacheReadTokens + $this->cacheWriteTokens;
    }

    public function plus(self $other): self
    {
        return new self(
            $this->inputTokens + $other->inputTokens,
            $this->outputTokens + $other->outputTokens,
            $this->cacheReadTokens + $other->cacheReadTokens,
            $this->cacheWriteTokens + $other->cacheWriteTokens,
            $this->costUsd + $other->costUsd,
        );
    }

    /** @return array<string, int|float> */
    public function toArray(): array
    {
        return [
            'input_tokens' => $this->inputTokens,
            'output_tokens' => $this->outputTokens,
            'cache_read_tokens' => $this->cacheReadTokens,
            'cache_write_tokens' => $this->cacheWriteTokens,
            'total_input_tokens' => $this->totalInputTokens(),
            'cost_usd' => round($this->costUsd, 6),
        ];
    }
}
