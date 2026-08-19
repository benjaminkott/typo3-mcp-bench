<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Harness\Adapter;

use TYPO3\McpBench\Harness\ToolCall;
use TYPO3\McpBench\Harness\Usage;

/**
 * Reads opencode's `--format json` event stream.
 *
 * opencode emits one JSON object per line and — unlike claude — has no single
 * result event, so a run's totals are the sum of its `step_finish` records.
 * Three details are easy to get wrong and each would corrupt a whole sweep:
 *
 *  - the answer is the *last assistant message*, and one message can arrive as
 *    several text parts, so parts are joined by messageID rather than taking
 *    the last one;
 *  - a tool call and its result share one `tool_use` event, with the result in
 *    `part.state.output` — there is no separate result event to pair up;
 *  - MCP tools are namespaced with the server name, but the separator is not
 *    contractual, so servers are matched as a prefix over known names.
 */
final readonly class OpencodeStreamParser
{
    /** @param list<string> $knownServers */
    public function parse(string $streamFile, array $knownServers = []): ParsedStream
    {
        if (!is_file($streamFile)) {
            return new ParsedStream('', [], new Usage(), 0, error: 'no stream file');
        }

        $usage = new Usage();
        $turns = 0;
        $toolCalls = [];
        /** @var array<string, list<string>> $textByMessage */
        $textByMessage = [];
        $lastMessageId = null;
        $firstTs = null;
        $lastTs = null;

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

            $timestamp = $event['timestamp'] ?? null;
            if (\is_int($timestamp)) {
                $firstTs ??= $timestamp;
                $lastTs = $timestamp;
            }

            $part = \is_array($event['part'] ?? null) ? $event['part'] : [];

            switch ($event['type'] ?? '') {
                case 'step_finish':
                    ++$turns;
                    $tokens = \is_array($part['tokens'] ?? null) ? $part['tokens'] : [];
                    $cache = \is_array($tokens['cache'] ?? null) ? $tokens['cache'] : [];
                    $usage = $usage->plus(new Usage(
                        inputTokens: (int)($tokens['input'] ?? 0),
                        outputTokens: (int)($tokens['output'] ?? 0),
                        cacheReadTokens: (int)($cache['read'] ?? 0),
                        cacheWriteTokens: (int)($cache['write'] ?? 0),
                        costUsd: (float)($part['cost'] ?? 0),
                    ));
                    break;

                case 'text':
                    $messageId = (string)($part['messageID'] ?? 'unknown');
                    $textByMessage[$messageId][] = (string)($part['text'] ?? '');
                    $lastMessageId = $messageId;
                    break;

                case 'tool_use':
                    $name = (string)($part['tool'] ?? '');
                    if ($name === '') {
                        break;
                    }
                    $state = \is_array($part['state'] ?? null) ? $part['state'] : [];
                    $output = (string)($state['output'] ?? '');
                    $input = $state['input'] ?? $part['input'] ?? null;
                    $toolCalls[] = new ToolCall(
                        name: $name,
                        server: self::serverFor($name, $knownServers),
                        inputBytes: $input === null ? 0 : \strlen(json_encode($input) ?: ''),
                        outputBytes: \strlen($output),
                        failed: ($state['status'] ?? '') === 'error',
                        input: ToolCall::preview($input),
                    );
                    break;
            }
        }
        fclose($handle);

        $answer = $lastMessageId !== null ? implode("\n", $textByMessage[$lastMessageId] ?? []) : '';

        return new ParsedStream(
            answer: trim($answer),
            toolCalls: $toolCalls,
            usage: $usage,
            turns: $turns,
            durationMs: $firstTs !== null && $lastTs !== null ? max(0, $lastTs - $firstTs) : 0,
        );
    }

    /**
     * @param list<string> $knownServers
     */
    private static function serverFor(string $toolName, array $knownServers): ?string
    {
        foreach ($knownServers as $server) {
            $normalisedTool = str_replace(['-', '.', ':'], '_', strtolower($toolName));
            $normalisedServer = str_replace(['-', '.', ':'], '_', strtolower($server));
            if (str_starts_with($normalisedTool, $normalisedServer)) {
                return $server;
            }
        }

        // Built-in tools are single, capitalised or lowercase words; anything
        // carrying a namespace separator is an MCP tool from a server we were
        // not told about. Recording it as MCP with an unknown server is more
        // useful than silently counting it as built-in.
        if (preg_match('/^([a-z0-9]+(?:[-_][a-z0-9]+)+)_/i', $toolName, $m) === 1) {
            return $m[1];
        }

        return null;
    }
}
