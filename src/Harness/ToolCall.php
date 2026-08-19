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
 *
 * `input` is a short, flattened preview of the arguments, and it is what turns
 * a ledger from "Bash eleven times" into an account of what the agent did.
 * Deliberately generic — arguments are JSON-encoded and cut, with no knowledge
 * of what any particular tool's parameters mean, because that knowledge would
 * be a hand-maintained description of somebody else's tool.
 */
final readonly class ToolCall
{
    public function __construct(
        public string $name,
        public ?string $server = null,
        public int $inputBytes = 0,
        public int $outputBytes = 0,
        public bool $failed = false,
        public string $input = '',
    ) {}

    /**
     * A one-line preview of a call's arguments, short enough to keep in a
     * committed ledger.
     *
     * The cap is the whole design: the full arguments are in the raw stream,
     * which is scratch and is not submitted, while this travels with the run
     * and has to stay small across a hundred and eighty rows.
     */
    public static function preview(mixed $input, int $limit = 160): string
    {
        if ($input === null || $input === [] || $input === '') {
            return '';
        }
        // Unescaped: the preview is read by a person, and `2>\/dev\/null` is
        // noise that costs characters the cap cannot spare.
        $text = \is_string($input)
            ? $input
            : (json_encode($input, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE) ?: '');
        $text = trim((string)preg_replace('/\s+/u', ' ', $text));

        return mb_strlen($text) > $limit ? mb_substr($text, 0, $limit - 1) . '…' : $text;
    }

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
            'input' => $this->input,
            'output_bytes' => $this->outputBytes,
            'failed' => $this->failed,
        ];
    }
}
