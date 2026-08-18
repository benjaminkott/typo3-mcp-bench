<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Config;

use TYPO3\McpBench\Support\BenchException;

/**
 * An MCP server the benchmark can attach to an arm.
 *
 * Deliberately generic: `typo3/dev-companion` is the first entry, not a special
 * case. `version_ref` names a checkout whose git SHA is stamped into every run
 * manifest — without it, comparing two runs weeks apart cannot tell an improved
 * server from an improved model.
 */
final readonly class McpServerConfig
{
    public const TRANSPORT_STDIO = 'stdio';
    public const TRANSPORT_HTTP = 'http';

    /**
     * @param list<string>          $command
     * @param array<string, string> $env
     * @param array<string, string> $headers
     */
    public function __construct(
        public string $name,
        public string $transport,
        public array $command = [],
        public ?string $url = null,
        public array $env = [],
        public array $headers = [],
        public ?string $versionRef = null,
        public ?string $description = null,
    ) {
        if ($transport === self::TRANSPORT_STDIO && $command === []) {
            throw new BenchException(sprintf('mcp.%s: a stdio server needs a command', $name));
        }
        if ($transport === self::TRANSPORT_HTTP && ($url === null || $url === '')) {
            throw new BenchException(sprintf('mcp.%s: an http server needs a url', $name));
        }
    }

    public static function fromDefinition(string $name, Definition $def): self
    {
        $def->rejectUnknownKeys(['transport', 'command', 'url', 'env', 'headers', 'version_ref', 'description']);

        return new self(
            name: $name,
            transport: $def->string('transport', self::TRANSPORT_STDIO),
            command: $def->stringList('command'),
            url: $def->stringOrNull('url'),
            env: $def->stringMap('env'),
            headers: $def->stringMap('headers'),
            versionRef: $def->stringOrNull('version_ref'),
            description: $def->stringOrNull('description'),
        );
    }
}
