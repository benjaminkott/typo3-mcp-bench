<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Harness;

/**
 * One tool invocation, with enough detail to answer "does this tool earn its
 * place": how often it fired, how many bytes it returned into the context, and
 * whether it failed.
 *
 * `server` is filled in for MCP tools. Harnesses namespace MCP tools by server
 * with different separators, so the name is split once here rather than being
 * re-guessed by every consumer.
 */
final readonly class ToolCall
{
    public function __construct(
        public string $name,
        public ?string $server = null,
        public int $inputBytes = 0,
        public int $outputBytes = 0,
        public bool $failed = false,
    ) {}

    public function isMcp(): bool
    {
        return $this->server !== null;
    }

    /**
     * The tool's own name, without the namespacing a harness added.
     *
     * Harnesses spell that namespace differently — claude uses
     * `mcp__<server>__<tool>`, opencode prefixes the server name directly — and
     * the tuning ledger has to group the same tool across both, so the prefix
     * is stripped in one place rather than re-guessed per consumer.
     */
    public function shortName(): string
    {
        if ($this->server === null) {
            return $this->name;
        }

        $pattern = sprintf('/^(mcp__)?%s[_:.\-]*/i', preg_quote($this->server, '/'));
        $short = preg_replace($pattern, '', $this->name) ?? $this->name;

        return $short !== '' ? $short : $this->name;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'short_name' => $this->shortName(),
            'server' => $this->server,
            'input_bytes' => $this->inputBytes,
            'output_bytes' => $this->outputBytes,
            'failed' => $this->failed,
        ];
    }
}
