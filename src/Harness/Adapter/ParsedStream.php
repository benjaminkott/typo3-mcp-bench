<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Harness\Adapter;

use TYPO3\McpBench\Harness\ToolCall;
use TYPO3\McpBench\Harness\ToolOutput;
use TYPO3\McpBench\Harness\Usage;

/** What a stream parser extracts, before wall-clock and process facts are added. */
final readonly class ParsedStream
{
    /**
     * @param list<ToolCall>   $toolCalls
     * @param list<ToolOutput> $toolOutputs what each call answered, in the same order
     */
    public function __construct(
        public string $answer,
        public array $toolCalls,
        public Usage $usage,
        public int $turns,
        public int $durationMs = 0,
        public ?string $error = null,
        public array $toolOutputs = [],
    ) {}
}
