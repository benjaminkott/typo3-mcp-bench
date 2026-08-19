<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Harness\Adapter;

use TYPO3\McpBench\Harness\ToolCall;
use TYPO3\McpBench\Harness\Usage;

/**
 * Reads Claude Code's `--output-format stream-json`.
 *
 * The shape is the mirror image of opencode's: there *is* a single terminal
 * `result` event carrying cost, usage, turns and the final text, but tool calls
 * and their results are split across two messages — a `tool_use` block in an
 * assistant message and a matching `tool_result` block in the following user
 * message — and must be paired by id to learn how many bytes a tool returned.
 *
 * The result event is trusted for totals where it exists, because it is
 * authoritative for cost; per-message usage is only summed as a fallback for a
 * run that was killed before the result arrived.
 */
final readonly class ClaudeStreamParser
{
    /** @param list<string> $knownServers */
    public function parse(string $streamFile, array $knownServers = []): ParsedStream
    {
        if (!is_file($streamFile)) {
            return new ParsedStream('', [], new Usage(), 0, error: 'no stream file');
        }

        /** @var array<string, array{name: string, input_bytes: int, input: string, skill: string|null}> $pendingCalls */
        $pendingCalls = [];
        /** @var list<ToolCall> $toolCalls */
        $toolCalls = [];
        $answer = '';
        $turns = 0;
        $usage = new Usage();
        $fallbackUsage = new Usage();
        $error = null;
        $durationMs = 0;

        $handle = fopen($streamFile, 'r');
        if ($handle === false) {
            return new ParsedStream('', [], new Usage(), 0, error: 'stream file unreadable');
        }

        while (($line = fgets($handle)) !== false) {
            $line = trim($line);
            if ($line === '' || $line[0] !== '{') {
                continue;
            }
            $event = json_decode($line, true);
            if (!\is_array($event)) {
                continue;
            }

            switch ($event['type'] ?? '') {
                case 'assistant':
                    $message = \is_array($event['message'] ?? null) ? $event['message'] : [];
                    $fallbackUsage = $fallbackUsage->plus(self::usageFrom($message['usage'] ?? null));
                    foreach ((array)($message['content'] ?? []) as $block) {
                        if (!\is_array($block)) {
                            continue;
                        }
                        if (($block['type'] ?? '') === 'tool_use') {
                            $pendingCalls[(string)($block['id'] ?? '')] = [
                                'name' => (string)($block['name'] ?? ''),
                                'input_bytes' => \strlen(json_encode($block['input'] ?? []) ?: ''),
                                'input' => ToolCall::preview($block['input'] ?? null),
                                'skill' => self::skillFrom((string)($block['name'] ?? ''), $block['input'] ?? null),
                            ];
                        }
                    }
                    break;

                case 'user':
                    $message = \is_array($event['message'] ?? null) ? $event['message'] : [];
                    foreach ((array)($message['content'] ?? []) as $block) {
                        if (!\is_array($block) || ($block['type'] ?? '') !== 'tool_result') {
                            continue;
                        }
                        $id = (string)($block['tool_use_id'] ?? '');
                        $call = $pendingCalls[$id] ?? null;
                        if ($call === null) {
                            continue;
                        }
                        unset($pendingCalls[$id]);
                        $toolCalls[] = new ToolCall(
                            name: $call['name'],
                            server: self::serverFor($call['name'], $knownServers),
                            inputBytes: $call['input_bytes'],
                            outputBytes: \strlen(self::flatten($block['content'] ?? '')),
                            failed: (bool)($block['is_error'] ?? false),
                            input: $call['input'],
                            skill: $call['skill'],
                        );
                    }
                    break;

                case 'result':
                    $turns = (int)($event['num_turns'] ?? 0);
                    $durationMs = (int)($event['duration_ms'] ?? 0);
                    $answer = \is_string($event['result'] ?? null) ? $event['result'] : '';
                    $usage = self::usageFrom($event['usage'] ?? null, (float)($event['total_cost_usd'] ?? 0));
                    if (($event['is_error'] ?? false) === true) {
                        $error = (string)($event['subtype'] ?? 'result reported an error');
                    }
                    break;
            }
        }
        fclose($handle);

        // A tool call with no result: the run was cut off mid-call. Recording it
        // with zero output bytes keeps the call count honest.
        foreach ($pendingCalls as $call) {
            $toolCalls[] = new ToolCall(
                name: $call['name'],
                server: self::serverFor($call['name'], $knownServers),
                inputBytes: $call['input_bytes'],
                outputBytes: 0,
                failed: true,
                input: $call['input'],
                skill: $call['skill'],
            );
        }

        return new ParsedStream(
            answer: trim($answer),
            toolCalls: $toolCalls,
            usage: $usage->totalInputTokens() > 0 || $usage->costUsd > 0 ? $usage : $fallbackUsage,
            turns: $turns,
            durationMs: $durationMs,
            error: $error,
        );
    }

    /**
     * The skill a call started, for the one tool that starts one.
     *
     * Claude Code runs every skill through a single `Skill` tool and answers it
     * with a fifty-byte acknowledgement; the skill's own text is injected into
     * the context instead of being returned. Nothing else in the call says
     * which skill that was, so it is read off the arguments here — the only
     * point where they are still whole.
     */
    private static function skillFrom(string $name, mixed $input): ?string
    {
        if ($name !== 'Skill' || !\is_array($input)) {
            return null;
        }
        $skill = $input['skill'] ?? null;

        return \is_string($skill) && $skill !== '' ? $skill : null;
    }

    private static function usageFrom(mixed $usage, float $costUsd = 0.0): Usage
    {
        if (!\is_array($usage)) {
            return new Usage(costUsd: $costUsd);
        }

        return new Usage(
            inputTokens: (int)($usage['input_tokens'] ?? 0),
            outputTokens: (int)($usage['output_tokens'] ?? 0),
            cacheReadTokens: (int)($usage['cache_read_input_tokens'] ?? 0),
            cacheWriteTokens: (int)($usage['cache_creation_input_tokens'] ?? 0),
            costUsd: $costUsd,
        );
    }

    /** tool_result content is either a string or a list of content blocks. */
    private static function flatten(mixed $content): string
    {
        if (\is_string($content)) {
            return $content;
        }
        if (!\is_array($content)) {
            return '';
        }
        $out = '';
        foreach ($content as $block) {
            if (\is_string($block)) {
                $out .= $block;
            } elseif (\is_array($block) && \is_string($block['text'] ?? null)) {
                $out .= $block['text'];
            } elseif (\is_array($block)) {
                $out .= json_encode($block) ?: '';
            }
        }

        return $out;
    }

    /**
     * Claude namespaces MCP tools as `mcp__<server>__<tool>`, which is exact —
     * no prefix guessing needed, and a name in that shape is MCP by definition
     * even if the server was not declared.
     *
     * @param list<string> $knownServers
     */
    private static function serverFor(string $toolName, array $knownServers): ?string
    {
        if (preg_match('/^mcp__([^_]+(?:_[^_]+)*?)__/', $toolName, $m) === 1) {
            return $m[1];
        }
        foreach ($knownServers as $server) {
            if (str_starts_with($toolName, 'mcp__' . $server)) {
                return $server;
            }
        }

        return null;
    }
}
