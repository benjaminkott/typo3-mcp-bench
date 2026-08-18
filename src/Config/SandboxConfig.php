<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Config;

/**
 * What a harness is allowed to see of the host.
 *
 * Every agent process runs with HOME, XDG_* and TMPDIR pointed inside `var/`,
 * so the user's global agent configuration can neither influence a measurement
 * nor be modified by one. That isolation would also cut off authentication, so
 * two narrow, explicit channels stay open: `inheritEnv` passes named variables
 * through (credentials, proxy settings), and `link` symlinks specific files or
 * directories — an auth token, not a whole config tree — into the sandbox home.
 *
 * Both are declared per harness in bench.yaml and recorded in the run manifest,
 * because "what the agent could see" is part of what a result means.
 */
final readonly class SandboxConfig
{
    /**
     * @param list<string>          $inheritEnv variable names or `PREFIX_*` globs
     * @param array<string, string> $link       destination inside the sandbox home => host source
     * @param array<string, string> $env        extra variables set inside the sandbox
     */
    public function __construct(
        public array $inheritEnv = [],
        public array $link = [],
        public array $env = [],
    ) {}

    public static function fromDefinition(Definition $def): self
    {
        $def->rejectUnknownKeys(['inherit_env', 'link', 'env']);

        return new self(
            inheritEnv: $def->stringList('inherit_env'),
            link: $def->stringMap('link'),
            env: $def->stringMap('env'),
        );
    }

    public function merge(self $other): self
    {
        return new self(
            inheritEnv: array_values(array_unique([...$this->inheritEnv, ...$other->inheritEnv])),
            link: [...$this->link, ...$other->link],
            env: [...$this->env, ...$other->env],
        );
    }
}
