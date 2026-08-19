<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Sandbox;

use TYPO3\McpBench\Config\SandboxConfig;
use TYPO3\McpBench\Support\BenchException;
use TYPO3\McpBench\Support\Fs;
use TYPO3\McpBench\Support\Paths;

/**
 * A private HOME for one agent process.
 *
 * The benchmark starts CLIs that read global configuration, write session
 * history and register MCP servers in the user's profile. Left alone they would
 * both contaminate the measurement — a globally installed MCP server would
 * quietly equip the control arm — and mutate the machine that runs it. So every
 * invocation gets HOME, XDG_CONFIG_HOME, XDG_DATA_HOME, XDG_CACHE_HOME,
 * XDG_STATE_HOME and TMPDIR pointed at a private directory, which sits beside
 * the targets rather than in `var/` because `$HOME` is legible to the agent and
 * every path inside this repository names the benchmark.
 *
 * The environment handed to the child is built from nothing, not filtered from
 * the parent: only PATH and a short list of locale variables are carried over
 * by default, plus whatever the harness explicitly declares it needs.
 */
final readonly class Sandbox
{
    /** Enough for a CLI to find its binaries and format text; nothing about identity. */
    private const ALWAYS_INHERIT = ['PATH', 'LANG', 'LC_ALL', 'TERM', 'SHELL', 'SSL_CERT_FILE', 'SSL_CERT_DIR'];

    public function __construct(
        public string $home,
        public string $tmp,
        /** @var array<string, string> */
        public array $env,
    ) {}

    public static function create(Paths $paths, string $runId, string $slot, ?SandboxConfig $config): self
    {
        $base = $paths->session(Fs::slug($runId), Fs::slug($slot));
        // The directory is named after the arm so a failed run can be found by
        // hand; HOME points one level deeper at a name that carries none of it,
        // because $HOME is legible to the agent and "…/shipped.typo3-14/" would
        // tell it which arm it is in.
        $home = $base . '/home/dev';
        $tmp = $base . '/tmp';

        foreach ([$home, $tmp, $home . '/.config', $home . '/.local/share', $home . '/.cache', $home . '/.local/state'] as $dir) {
            Fs::ensureDirectory($dir);
        }

        $env = [];
        foreach (self::ALWAYS_INHERIT as $name) {
            $value = getenv($name);
            if ($value !== false && $value !== '') {
                $env[$name] = $value;
            }
        }

        $config ??= new SandboxConfig();
        foreach (self::resolveInherited($config->inheritEnv) as $name => $value) {
            $env[$name] = $value;
        }

        $env['HOME'] = $home;
        $env['XDG_CONFIG_HOME'] = $home . '/.config';
        $env['XDG_DATA_HOME'] = $home . '/.local/share';
        $env['XDG_CACHE_HOME'] = $home . '/.cache';
        $env['XDG_STATE_HOME'] = $home . '/.local/state';
        $env['TMPDIR'] = $tmp;

        foreach ($config->env as $name => $value) {
            $env[$name] = $value;
        }

        self::linkCredentials($home, $config->link);

        return new self($home, $tmp, $env);
    }

    /**
     * Credentials stay on the host and are exposed as symlinks, one path at a
     * time. Linking a whole config directory would defeat the isolation, so a
     * directory is allowed only when it is named explicitly.
     *
     * @param array<string, string> $links
     */
    private static function linkCredentials(string $home, array $links): void
    {
        foreach ($links as $destination => $source) {
            $source = self::expandHome($source);
            if (!file_exists($source)) {
                // A missing credential file is normal (a different auth method,
                // a harness not in use); failing here would block unrelated arms.
                continue;
            }
            $target = $home . '/' . ltrim($destination, '/');
            if (str_contains($destination, '..')) {
                throw new BenchException(sprintf('sandbox link destination escapes the sandbox: %s', $destination));
            }
            Fs::ensureDirectory(\dirname($target));
            if (is_link($target) || file_exists($target)) {
                continue;
            }
            @symlink($source, $target);
        }
    }

    /**
     * @param list<string> $names
     *
     * @return array<string, string>
     */
    private static function resolveInherited(array $names): array
    {
        $out = [];
        foreach ($names as $name) {
            if (str_ends_with($name, '*')) {
                $prefix = rtrim($name, '*');
                foreach (getenv() as $key => $value) {
                    if (str_starts_with($key, $prefix)) {
                        $out[$key] = $value;
                    }
                }
                continue;
            }
            $value = getenv($name);
            if ($value !== false && $value !== '') {
                $out[$name] = $value;
            }
        }

        return $out;
    }

    private static function expandHome(string $path): string
    {
        if (!str_starts_with($path, '~/')) {
            return $path;
        }
        $realHome = getenv('HOME') ?: '';

        return $realHome . substr($path, 1);
    }

    /** @param array<string, string> $extra */
    public function withEnv(array $extra): self
    {
        return new self($this->home, $this->tmp, [...$this->env, ...$extra]);
    }
}
