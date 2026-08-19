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
 * escape hatch, and a path legitimately outside — a checkout under test — goes
 * through {@see external()} instead, which never writes.
 *
 * The exception is everything the agent itself can see. A target workspace and
 * a sandbox home are addresses the agent can read off `pwd` and `$HOME`, and
 * inside this checkout every one of them names the benchmark. Those two live
 * outside deliberately, through {@see targets()} and {@see session()}, and
 * {@see targetPath()} refuses a configured target that would come back in.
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

    /**
     * Where targets are built and agents are run: a sibling of this
     * repository, never a directory inside it.
     *
     * The reason is the agent rather than tidiness. Its working directory is
     * the first thing it learns about the project it has been dropped into,
     * and every path inside this checkout says "typo3-mcp-bench" — which tells
     * it that its answers are being scored. A harness that collects
     * instruction files from parent directories compounds it: Claude Code
     * reads CLAUDE.md from the working directory up to the filesystem root and
     * across git boundaries, so a target below this repository would be handed
     * the conventions of the experiment being run on it as project
     * instructions.
     *
     * The name is the fictional customer the fixtures build a site for, so the
     * path reads as an ordinary project checkout from end to end.
     */
    public function targets(): string
    {
        return \dirname($this->root) . '/riverside';
    }

    /**
     * Sandbox homes, one per run and slot.
     *
     * Outside the repository for the same reason targets are: $HOME is legible
     * to the agent, and a home under a directory named after the benchmark
     * says what the benchmark spends everything else concealing.
     */
    public function session(string ...$segments): string
    {
        return implode('/', [$this->targets() . '/.sessions', ...$segments]);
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
     * Resolves the directory a target is built in.
     *
     * The containment rule that governs every other configured path is
     * inverted here, and refusing is the point: a relative path resolves
     * against {@see targets()} instead of the repository, and any path that
     * lands inside the repository is rejected. A target that quietly built
     * itself below this checkout would be measured with the experiment's own
     * name in its working directory.
     */
    public function targetPath(string $label, string $path): string
    {
        $resolved = $this->lexicalResolve($path, $this->targets());
        if ($this->isInside($resolved)) {
            throw new BenchException(sprintf(
                "%s builds the target inside the benchmark repository.\n  %s = %s\n"
                . "  The agent's working directory is legible to it, and every path in here names\n"
                . "  the experiment. Give it a path outside %s — relative paths resolve against %s.",
                $label,
                $label,
                $resolved,
                $this->root,
                $this->targets(),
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

    /** Resolves `.`/`..` against a base without requiring the path to exist. */
    private function lexicalResolve(string $path, ?string $base = null): string
    {
        if (!str_starts_with($path, '/')) {
            $path = ($base ?? $this->root) . '/' . $path;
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
