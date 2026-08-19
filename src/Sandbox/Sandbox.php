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
 * Legible in full, not by its last segment. An agent reads the whole absolute
 * path — out of an environment variable, out of a stack trace, out of any error
 * message a tool happens to print — so a single directory in the middle of it
 * naming the run and the arm is enough to tell whatever reads it that it is one
 * side of a comparison, and which side. That is a measurement error in the
 * flattering direction, so nothing on the way to `$HOME` carries a name.
 *
 * The environment handed to the child is built from nothing, not filtered from
 * the parent: only PATH and a short list of locale variables are carried over
 * by default, plus whatever the harness explicitly declares it needs.
 *
 * The process table is the other way in, and closing it is what {@see wrap()}
 * does. A `ps` from inside an agent reads the whole machine, including the
 * sweep that started it — its command line names every arm of the comparison —
 * and anything else its operator happens to be running from this checkout. No
 * amount of care over `$HOME` helps against that, so an agent runs in its own
 * PID namespace where the only processes are its own.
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
        /** The opaque directory holding both, recorded per run so a failure is still findable by hand. */
        public string $directory = '',
    ) {}

    /**
     * The command, in a private PID namespace where one exists.
     *
     * Unprivileged namespaces are a Linux facility and a machine can have them
     * switched off, so this degrades to running the command as it stands rather
     * than refusing to measure. What is lost then is recorded per run instead
     * of assumed — a result that cannot say whether its agents could see the
     * benchmark is worth less than one that says they could.
     *
     * `--map-current-user` keeps the uid, so files the agent writes still
     * belong to whoever started the sweep. `--kill-child` matters for the
     * timeout: the namespace's init is a child of `unshare`, and without it a
     * killed run leaves the agent alive with nothing watching it.
     *
     * @param list<string> $command
     *
     * @return list<string>
     */
    public static function wrap(array $command): array
    {
        return self::isolatesProcesses()
            ? ['unshare', '--user', '--map-current-user', '--pid', '--fork', '--kill-child', '--mount-proc', '--', ...$command]
            : $command;
    }

    /** Probed once, by doing it: the flags exist on machines where the kernel still refuses. */
    public static function isolatesProcesses(): bool
    {
        static $available = null;
        if ($available === null) {
            $probe = (new ProcessRunner())->run(
                ['unshare', '--user', '--map-current-user', '--pid', '--fork', '--kill-child', '--mount-proc', '--', 'true'],
                sys_get_temp_dir(),
                ['PATH' => getenv('PATH') ?: ''],
                10,
            );
            $available = $probe->exitCode === 0;
        }

        return $available;
    }

    /**
     * A directory name that says nothing about what is being measured.
     *
     * Derived rather than random, so the same run and slot always land in the
     * same place and a second look finds the first one's files. What it is
     * derived from stays on this side of the fence: the run records the mapping
     * in its ledger, where no agent reads it.
     */
    private static function opaque(string $runId, string $slot): string
    {
        return substr(hash('sha256', $runId . "\0" . $slot), 0, 16);
    }

    public static function create(Paths $paths, string $runId, string $slot, ?SandboxConfig $config): self
    {
        $base = $paths->session(self::opaque($runId, $slot));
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

        return new self($home, $tmp, $env, basename($base));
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
        return new self($this->home, $this->tmp, [...$this->env, ...$extra], $this->directory);
    }
}
