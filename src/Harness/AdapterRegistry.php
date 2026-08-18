<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Harness;

use TYPO3\McpBench\Harness\Adapter\ClaudeAdapter;
use TYPO3\McpBench\Harness\Adapter\OpencodeAdapter;
use TYPO3\McpBench\Support\BenchException;

/**
 * Resolves a harness's `adapter:` key to the implementation that drives it.
 *
 * Adding a harness is one class plus one line here — the registry is the only
 * place the rest of the benchmark learns that a new CLI exists.
 */
final class AdapterRegistry
{
    /** @var array<string, HarnessAdapter> */
    private array $adapters = [];

    public function __construct(HarnessAdapter ...$adapters)
    {
        foreach ($adapters === [] ? self::defaults() : $adapters as $adapter) {
            $this->adapters[$adapter->name()] = $adapter;
        }
    }

    /** @return list<HarnessAdapter> */
    private static function defaults(): array
    {
        return [new OpencodeAdapter(), new ClaudeAdapter()];
    }

    public function get(string $name): HarnessAdapter
    {
        return $this->adapters[$name] ?? throw new BenchException(sprintf(
            'no adapter for harness "%s" — available: %s',
            $name,
            implode(', ', array_keys($this->adapters)),
        ));
    }

    public function has(string $name): bool
    {
        return isset($this->adapters[$name]);
    }

    /** @return list<string> */
    public function names(): array
    {
        return array_keys($this->adapters);
    }
}
