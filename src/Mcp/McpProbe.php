<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Mcp;

use TYPO3\McpBench\Config\McpServerConfig;
use TYPO3\McpBench\Sandbox\ProcessRunner;
use TYPO3\McpBench\Sandbox\Sandbox;
use TYPO3\McpBench\Support\BenchException;

/**
 * Talks to an MCP server directly, with no model in the loop.
 *
 * This is not a benchmark arm — it is the reference measurement that makes the
 * others interpretable. It answers, deterministically and for free, what every
 * session pays before a single question is asked: how many tools a server
 * registers and how many bytes their schemas occupy in the context window. Pair
 * that with the tuning ledger and a tool that never fires stops being an
 * abstraction and becomes a number you can cut.
 *
 * Speaks the stdio transport by hand rather than pulling in an SDK: one
 * `initialize`, one `tools/list`, then done.
 */
final readonly class McpProbe
{
    public function __construct(
        private ProcessRunner $runner = new ProcessRunner(),
    ) {}

    public function inspect(McpServerConfig $server, Sandbox $sandbox, string $workingDirectory, int $timeoutSeconds = 60): McpInventory
    {
        if ($server->transport !== McpServerConfig::TRANSPORT_STDIO) {
            throw new BenchException(sprintf(
                'mcp.%s: only stdio servers can be probed directly (transport is %s)',
                $server->name,
                $server->transport,
            ));
        }

        $requests = [
            [
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'initialize',
                'params' => [
                    'protocolVersion' => '2024-11-05',
                    'capabilities' => new \stdClass(),
                    'clientInfo' => ['name' => 'typo3-mcp-bench', 'version' => '1.0'],
                ],
            ],
            ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
            ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list', 'params' => new \stdClass()],
        ];

        $input = '';
        foreach ($requests as $request) {
            $input .= json_encode($request) . "\n";
        }

        $result = $this->runner->run(
            command: $server->command,
            workingDirectory: $workingDirectory,
            env: [...$sandbox->env, ...$server->env],
            timeoutSeconds: $timeoutSeconds,
            input: $input,
        );

        $tools = $this->extractTools($result->stdout);
        if ($tools === null) {
            throw new BenchException(sprintf(
                "mcp.%s did not answer tools/list.\n  command: %s\n  stderr: %s",
                $server->name,
                implode(' ', $server->command),
                trim(substr($result->stderr, -500)) ?: '(empty)',
            ));
        }

        return McpInventory::fromToolList($server->name, $tools);
    }

    /**
     * @return list<array<string, mixed>>|null
     */
    private function extractTools(string $stdout): ?array
    {
        foreach (explode("\n", $stdout) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] !== '{') {
                continue;
            }
            $message = json_decode($line, true);
            if (!\is_array($message) || ($message['id'] ?? null) !== 2) {
                continue;
            }
            $tools = $message['result']['tools'] ?? null;

            return \is_array($tools) ? array_values(array_filter($tools, is_array(...))) : [];
        }

        return null;
    }
}
