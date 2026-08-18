<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Support;

/**
 * Every filesystem location the benchmark is allowed to touch.
 *
 * The benchmark builds a real TYPO3 install and turns an agent with file tools
 * loose in it, so containment is a hard rule rather than a convention: any path
 * derived from configuration is resolved against the repository root and
 * asserted to stay inside it. `BENCH_ALLOW_OUTSIDE=1` is the single, explicit
 * escape hatch, and the one path legitimately outside — a checkout under test —
 * goes through {@see external()} instead, which never writes.
 */
final readonly class Paths
{
    private function __construct(
        public string $root,
    ) {}

    public static function fromRepositoryRoot(?string $root = null): self
    {
        $root = $root ?? \dirname(__DIR__, 2);
        $real = realpath($root);
        if ($real === false) {
            throw new BenchException(sprintf('repository root does not exist: %s', $root));
        }

        return new self($real);
    }

    public function cases(): string
    {
        return $this->root . '/cases';
    }

    public function runs(): string
    {
        return $this->root . '/runs';
    }

    public function targets(): string
    {
        return $this->root . '/targets';
    }

    public function fixtures(): string
    {
        return $this->root . '/fixtures';
    }

    public function web(): string
    {
        return $this->root . '/web';
    }

    /** Scratch, sandbox homes and raw streams. Never versioned. */
    public function var(string ...$segments): string
    {
        return implode('/', [$this->root . '/var', ...$segments]);
    }

    public function configFile(): string
    {
        return $this->root . '/bench.yaml';
    }

    /** Optional, git-ignored overlay for machine-specific paths and credentials. */
    public function localConfigFile(): string
    {
        return $this->root . '/bench.local.yaml';
    }

    public function baselineFile(): string
    {
        return $this->root . '/baseline.json';
    }

    /**
     * Resolves a configured path against the repository root and refuses to
     * leave it. Relative paths are the norm; absolute ones must still land
     * inside unless containment is explicitly waived.
     */
    public function resolve(string $label, string $path): string
    {
        $resolved = $this->lexicalResolve($path);
        if (!$this->isInside($resolved) && getenv('BENCH_ALLOW_OUTSIDE') !== '1') {
            throw new BenchException(sprintf(
                "%s points outside the benchmark repository.\n  %s = %s\n  allowed root: %s\n"
                . '  Set BENCH_ALLOW_OUTSIDE=1 only if you really want the benchmark writing there.',
                $label,
                $label,
                $resolved,
                $this->root,
            ));
        }

        return $resolved;
    }

    /**
     * A path the benchmark reads but never writes — a checkout under test, a
     * skill source directory. Resolved, not contained.
     */
    public function external(string $path): string
    {
        return $this->lexicalResolve($path);
    }

    public function isInside(string $absolutePath): bool
    {
        return $absolutePath === $this->root || str_starts_with($absolutePath, $this->root . '/');
    }

    /** Resolves `.`/`..` without requiring the path to exist. */
    private function lexicalResolve(string $path): string
    {
        if (!str_starts_with($path, '/')) {
            $path = $this->root . '/' . $path;
        }

        $out = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                array_pop($out);
                continue;
            }
            $out[] = $segment;
        }

        return '/' . implode('/', $out);
    }
}
