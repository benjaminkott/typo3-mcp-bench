<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Config;

/**
 * One agent harness the benchmark can drive.
 *
 * `adapter` selects the code that knows how to invoke it and how to read its
 * event stream; `config` is a native configuration fragment merged into the
 * project config the adapter generates (opencode's `opencode.json`, claude's
 * settings), which is how provider definitions and model options reach the
 * harness without the benchmark having to model them.
 */
final readonly class HarnessConfig
{
    /**
     * @param array<string, mixed>  $config
     * @param array<string, string> $env
     * @param list<string>          $extraArgs
     */
    public function __construct(
        public string $name,
        public string $adapter,
        public string $bin,
        public array $config = [],
        public array $env = [],
        public array $extraArgs = [],
        public SandboxConfig $sandbox = new SandboxConfig(),
        public ?string $description = null,
    ) {}

    public static function fromDefinition(string $name, Definition $def): self
    {
        $def->rejectUnknownKeys(['adapter', 'bin', 'config', 'env', 'args', 'sandbox', 'description']);
        $adapter = $def->string('adapter', $name);

        return new self(
            name: $name,
            adapter: $adapter,
            bin: $def->string('bin', $adapter),
            config: $def->map('config'),
            env: $def->stringMap('env'),
            extraArgs: $def->stringList('args'),
            sandbox: SandboxConfig::fromDefinition($def->child('sandbox')),
            description: $def->stringOrNull('description'),
        );
    }
}
