<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Harness;

/**
 * One agent run, in terms every harness can be reduced to.
 *
 * Adapters differ wildly in what they emit — opencode has no single result
 * event and must be summed from per-step records, claude has one — so this
 * shape is what the rest of the benchmark is allowed to know. Anything a
 * specific harness reports beyond it stays in the raw stream file, which is
 * kept for exactly that reason.
 */
final readonly class AgentResult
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
        public int $durationMs,
        public bool $failed = false,
        public ?string $error = null,
        public ?string $streamFile = null,
        public array $toolOutputs = [],
    ) {}

    public static function failure(string $error, int $durationMs = 0, ?string $streamFile = null): self
    {
        return new self('', [], new Usage(), 0, $durationMs, true, $error, $streamFile);
    }

    /** @return list<ToolCall> */
    public function mcpCalls(?string $server = null): array
    {
        return array_values(array_filter(
            $this->toolCalls,
            static fn (ToolCall $c): bool => $c->isMcp() && ($server === null || $c->server === $server),
        ));
    }

    /** @return list<ToolCall> */
    public function skillCalls(): array
    {
        return array_values(array_filter($this->toolCalls, static fn (ToolCall $c): bool => $c->isSkill()));
    }

    /**
     * The skills this run loaded, in the order it loaded them, repeats included.
     *
     * A repeat is a fact about the run rather than noise: a skill loaded twice
     * was paid for twice, and collapsing the list would hide that.
     *
     * @return list<string>
     */
    public function skillsUsed(): array
    {
        return array_map(static fn (ToolCall $c): string => (string)$c->skill, $this->skillCalls());
    }

    /** What the whole run put into the context, over the steps that could be measured. */
    public function contextTokens(): int
    {
        return array_sum(array_map(static fn (ToolCall $c): int => $c->contextTokens ?? 0, $this->toolCalls));
    }

    public function toolOutputBytes(): int
    {
        return array_sum(array_map(static fn (ToolCall $c): int => $c->outputBytes, $this->toolCalls));
    }

    /** @return array<string, int> tool name => call count */
    public function toolCounts(): array
    {
        $counts = [];
        foreach ($this->toolCalls as $call) {
            $counts[$call->name] = ($counts[$call->name] ?? 0) + 1;
        }
        ksort($counts);

        return $counts;
    }
}
