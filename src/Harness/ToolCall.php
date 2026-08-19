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
     * A call's arguments, small enough to keep in a committed ledger.
     *
     * Each value is clipped on its own and the result is re-encoded, so what
     * comes out is still valid JSON. Clipping the encoded string instead — the
     * obvious way — produces a fragment nothing can parse, and a reader is back
     * to squinting at a truncated blob.
     *
     * Two caps, because the arguments of a single call are unbounded in both
     * directions: one long value and one tool that passes forty of them. What
     * is dropped is dropped from the end, since the first argument is almost
     * always the one that says what the call did.
     *
     * The full arguments are in the raw stream, which is scratch and is not
     * submitted. This travels with the run and has to stay small across a
     * hundred and eighty rows.
     */
    public static function preview(mixed $input, int $perValue = 160, int $total = 400): string
    {
        if ($input === null || $input === [] || $input === '') {
            return '';
        }
        if (!\is_array($input)) {
            return self::clip(\is_string($input) ? $input : (self::encode($input)), $perValue);
        }

        $out = [];
        foreach ($input as $key => $value) {
            $text = \is_string($value) ? $value : self::encode($value);
            $candidate = [...$out, (string)$key => self::clip($text, $perValue)];
            if ($out !== [] && \strlen(self::encode($candidate)) > $total) {
                break;
            }
            $out = $candidate;
        }

        return self::encode($out);
    }

    private static function clip(string $text, int $limit): string
    {
        $text = trim((string)preg_replace('/\s+/u', ' ', $text));

        return mb_strlen($text) > $limit ? mb_substr($text, 0, $limit - 1) . '…' : $text;
    }

    /** Unescaped: the preview is read by a person, and `2>\/dev\/null` costs characters for nothing. */
    private static function encode(mixed $value): string
    {
        return json_encode($value, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE) ?: '';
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
