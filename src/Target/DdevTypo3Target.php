<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Target;

use TYPO3\McpBench\Config\Definition;
use TYPO3\McpBench\Config\SubjectConfig;
use TYPO3\McpBench\Sandbox\ProcessResult;
use TYPO3\McpBench\Sandbox\ProcessRunner;
use TYPO3\McpBench\Support\BenchException;
use TYPO3\McpBench\Support\Fs;
use TYPO3\McpBench\Support\Paths;

/**
 * A real TYPO3 installation in its own DDEV project.
 *
 * Two decisions here shape every result the benchmark produces.
 *
 * The docroot is a normal host directory, not a container-only volume. Agent
 * CLIs run on the host, so a container-only target would leave the control arm
 * with no file access at all — it could reach the project only through `ddev
 * exec cat` — which handicaps the control and inflates whatever the MCP server
 * is credited with. Both arms get the file access a real developer has.
 *
 * Reset restores a database snapshot *and* the working tree. A code-change case
 * that adds a TCA field and a database column must leave no trace, or the next
 * repetition is answering a different question than the first one did.
 *
 * Checkouts under test are bind-mounted read-only and pulled in as Composer
 * path repositories, so the target measures whatever is checked out — not a
 * published release, and never a copy that has drifted.
 */
final readonly class DdevTypo3Target implements Target
{
    private const SNAPSHOT = 'clean';
    /**
     * The master with no subject installed. Named rather than implied, because
     * `var/master/<target>/` now holds one directory per arm's starting state
     * and the control arm's is one of them, not the parent of the others.
     */
    private const BASE_MASTER = '@base';
    /** Where DDEV mounts the project inside the web container. */
    private const CONTAINER_ROOT = '/var/www/html';

    private string $workspace;
    private string $projectName;
    private string $typo3Constraint;
    private string $basePackage;
    private string $database;
    private string $phpVersion;
    private string $docroot;
    private string $adminPassword;
    /** @var array<string, string> container path => host path */
    private array $mounts;
    /** @var array<string, string> composer repository name => path */
    private array $composerRepositories;
    /** @var list<string> */
    private array $require;
    /** @var list<string> */
    private array $fixtures;
    /** @var array<string, string> */
    private array $configuration;
    /** @var list<string> */
    private array $additionalPhp;
    /** @var list<string> */
    private array $postInstall;
    private string $projectTitle;

    /** @param list<SubjectConfig> $subjects */
    public function __construct(
        private string $name,
        Definition $options,
        private Paths $paths,
        private ProcessRunner $runner,
        private array $subjects = [],
    ) {
        $options->rejectUnknownKeys([
            'path', 'project_name', 'project_title', 'typo3', 'base_package', 'database', 'php_version', 'docroot', 'admin_password',
            'mounts', 'composer_repositories', 'require', 'fixtures', 'configuration',
            'additional_php', 'post_install',
        ]);

        $this->workspace = $paths->targetPath(
            sprintf('targets.%s.options.path', $name),
            $options->string('path', $name),
        );
        $this->projectName = $options->string('project_name', $name);
        // What TYPO3 prints in the backend and writes into settings.php. It is
        // the first thing an agent reads about the project it has been dropped
        // into, so it names the site, never the experiment.
        $this->projectTitle = $options->string('project_title', $this->projectName);
        $this->typo3Constraint = $options->string('typo3', '^14');
        // `t3/cms`, which the predecessor used, was never published for TYPO3
        // 14 — a metapackage that stops being maintained pins the benchmark to
        // the last version it covered. The base distribution is TYPO3's own and
        // tracks every major.
        $this->basePackage = $options->string('base_package', 'typo3/cms-base-distribution');
        // SQLite by default, for one reason: reset. Restoring a MySQL snapshot
        // costs ~16 seconds and happens before every single run — 45 minutes of
        // a 170-run sweep spent on something that measures nothing. Replacing a
        // file costs milliseconds. Set `database: mysql` to check a result
        // against the DBMS production actually runs.
        $this->database = $options->string('database', 'sqlite');
        $this->phpVersion = $options->string('php_version', '8.4');
        $this->docroot = $options->string('docroot', 'public');
        $this->adminPassword = $options->string('admin_password', 'Local-Dev-1!');
        $this->mounts = $options->stringMap('mounts');
        $this->composerRepositories = $options->stringMap('composer_repositories');
        $this->require = $options->stringList('require');
        $this->fixtures = $options->stringList('fixtures');
        $this->configuration = $options->stringMap('configuration');
        $this->additionalPhp = $options->stringList('additional_php');
        $this->postInstall = $options->stringList('post_install');
    }

    public function name(): string
    {
        return $this->name;
    }

    public function workspace(): string
    {
        return $this->workspace;
    }

    public function siteUrl(): string
    {
        return sprintf('https://%s.ddev.site', $this->projectName);
    }

    public function unavailableReason(): ?string
    {
        if (!$this->hasBinary('ddev')) {
            return 'ddev is not on PATH';
        }
        if (!is_dir($this->workspace . '/.ddev')) {
            return sprintf('no DDEV project at %s — run `bench target:setup %s`', $this->workspace, $this->name);
        }
        if (!is_file($this->markerFile())) {
            return sprintf('the target at %s is incomplete — a previous setup did not finish', $this->workspace);
        }
        if (!is_dir($this->masterDirectory())) {
            return sprintf('target %s has no master to copy runs from — run `bench target:setup %s`', $this->name, $this->name);
        }
        foreach ($this->subjects as $subject) {
            if (!is_dir($this->masterDirectory($subject->name))) {
                // `target:setup --recreate` would also produce it, at the price
                // of rebuilding TYPO3 and every other subject's master — which
                // changes what the arms already recorded against them compare to.
                return sprintf(
                    'target %s has no master for subject "%s" — run `bench subject:build %s --target %s`',
                    $this->name,
                    $subject->name,
                    $subject->name,
                    $this->name,
                );
            }
        }

        return null;
    }

    public function setup(bool $recreate, \Closure $progress): void
    {
        if (!$this->hasBinary('ddev')) {
            throw new BenchException('ddev is required to build a ddev-typo3 target but is not on PATH');
        }
        if (is_dir($this->workspace) && $recreate) {
            $progress(sprintf('removing the existing project at %s', $this->workspace));
            $this->ddev(['delete', '-Oy'], allowFailure: true);
            Fs::remove($this->workspace);
        }
        if (is_dir($this->workspace)) {
            throw new BenchException(sprintf(
                'a target already exists at %s — pass --recreate to rebuild it',
                $this->workspace,
            ));
        }

        Fs::ensureDirectory($this->workspace);

        // Fixtures are staged before `ddev start`: copying them in afterwards
        // races the bind mount, and Composer then resolves a path repository
        // against a directory the container has not yet seen.
        $this->stageFixtures($progress);
        $this->writeDdevConfig($progress);

        $progress('starting DDEV');
        $this->ddev(['start']);

        $this->installTypo3($progress);
        $this->installFixtures($progress);
        $this->runPostInstall($progress);
        $this->initialiseGit($progress);

        if (!$this->usesSqlite()) {
            $progress('taking the clean database snapshot');
            // `ddev snapshot` ignores -p and silently prints help instead, so it
            // is always run from inside the project directory.
            $this->ddev(['snapshot', '--name', self::SNAPSHOT]);
        } else {
            // The file database is part of the workspace and travels with the
            // master, so it needs no separate copy — only a checkpoint, or the
            // seeded rows would still be in the write-ahead log.
            $progress('checkpointing the database');
            $this->checkpointSqlite();
        }

        // The whole master directory goes first. It holds one subdirectory per
        // arm's starting state, and a stale one left over from an earlier
        // layout or a subject since renamed is a workspace some future run
        // would happily start from.
        Fs::remove($this->paths->var('master', $this->name));

        // Recorded before the marker, and before any arm has touched the
        // project: this copy is what a control run starts from.
        $this->recordMaster(null, $progress);
        $this->recordSubjectMasters($progress);

        // Written last, and outside the project: until it exists, what is on
        // disk is an unfinished build that later commands must not take at face
        // value. It lives in var/ because it is the benchmark's bookkeeping and
        // has no business inside the system under test — and because a reset
        // replaces the workspace wholesale, which would delete it.
        Fs::write($this->markerFile(), json_encode([
            'target' => $this->name,
            'project_name' => $this->projectName,
            'site_url' => $this->siteUrl(),
            'typo3' => $this->typo3Constraint,
            'database' => $this->database,
        ], \JSON_PRETTY_PRINT) . "\n");

        $progress(sprintf('done — %s/typo3/ (admin / %s)', $this->siteUrl(), $this->adminPassword));
    }

    /**
     * Replaces the workspace with the master built at setup time.
     *
     * Not a repair of what a run left behind. `git reset` restores tracked
     * files and `git clean` removes untracked ones, which leaves everything git
     * was told to ignore — vendor/, var/, a composer.json an agent edited.
     * Those are exactly the places a capable agent reaches, and nothing would
     * have reported the difference.
     *
     * rsync makes the workspace identical to the master and transfers only what
     * differs, so the guarantee is a copy while the cost is proportional to
     * what the last run touched.
     */
    public function reset(?string $subject = null): void
    {
        $master = $this->masterDirectory($subject);
        if (!is_dir($master)) {
            throw new BenchException(sprintf(
                $subject === null
                    ? 'target %s has no master to reset from at %s — run `bench target:setup %s`'
                    : 'target %1$s has no master for subject "%4$s" at %2$s — run `bench target:setup %3$s`',
                $this->name,
                $master,
                $this->name,
                (string)$subject,
            ));
        }

        $this->rsync($master, $this->workspace, sprintf('restore target %s from its master', $this->name));

        // A file database travels with the workspace; a server does not.
        if (!$this->usesSqlite()) {
            // A snapshot restore replaces the data but not the caches that were
            // built against it, so this one still needs flushing.
            $this->restoreSnapshot();
            $this->exec('vendor/bin/typo3 cache:flush', timeoutSeconds: 120);
        }

        // No flush for a file database: the master's caches were built against
        // the master's data and both have just been restored together, so the
        // workspace is byte-identical to a state that was already consistent.
        // Flushing would write to the database and cost a container round-trip
        // for nothing — and it is the only thing that made a restored target
        // differ from its master at all.
    }

    /**
     * The workspace's difference from its master, as rsync would report it.
     *
     * A dry run, so it reads state and changes none. `--delete` is what surfaces
     * files that exist only in the workspace, which is the interesting half:
     * those are what provisioning wrote.
     *
     * @return list<string>
     */
    public function changesSinceReset(?string $subject = null): array
    {
        $master = $this->masterDirectory($subject);
        if (!is_dir($master)) {
            return [];
        }

        $result = $this->runner->run(
            [
                'rsync', '-rlptn', '--delete', '--out-format=%i %n',
                // TYPO3's own runtime scratch, and the benchmark's git
                // bookkeeping. Installing anything invalidates a cache and
                // writes a deprecation log, and reporting that as part of what
                // a tool provides buries the two lines that matter under noise
                // no arm differs by.
                '--exclude=/var/cache/', '--exclude=/var/log/', '--exclude=/var/transient/',
                '--exclude=/var/session/', '--exclude=/var/lock/', '--exclude=/.git/',
                rtrim($master, '/') . '/',
                rtrim($this->workspace, '/') . '/',
            ],
            $this->paths->root,
            $this->hostEnv(),
            300,
        );
        if (!$result->isSuccessful()) {
            return [];
        }

        $changed = [];
        foreach (explode("\n", $result->stdout) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            // "*deleting path" is a file the workspace has and the master does
            // not; anything else itemised is a file whose content differs.
            $path = str_starts_with($line, '*deleting')
                ? trim(substr($line, \strlen('*deleting')))
                : trim((string)strstr($line, ' '));
            if ($path === '' || str_ends_with($path, '/')) {
                continue;
            }
            $changed[$path] = true;
        }

        ksort($changed);

        return array_keys($changed);
    }

    private function restoreSnapshot(): void
    {
        // A single container hiccup should cost one retry, not a whole sweep.
        for ($attempt = 1; $attempt <= 3; ++$attempt) {
            $result = $this->ddev(['snapshot', 'restore', self::SNAPSHOT], allowFailure: true);
            if (str_contains($result->stdout . $result->stderr, 'was restored')) {
                return;
            }
            sleep(5);
        }

        throw new BenchException(sprintf(
            'could not restore the "%s" snapshot in %s after 3 attempts — target state is dirty, aborting',
            self::SNAPSHOT,
            $this->name,
        ));
    }

    /**
     * The built target, kept aside and never run against.
     *
     * Recorded before any arm is provisioned. A master taken afterwards carries
     * that arm's configuration into every later run — including the control
     * arm, which would then hold the very server it exists to be measured
     * without.
     */
    private function masterDirectory(?string $subject = null): string
    {
        return $this->paths->var('master', $this->name, $subject ?? self::BASE_MASTER);
    }

    /** The benchmark's own record of this target, kept out of the target. */
    private function markerFile(): string
    {
        return $this->paths->var('targets', $this->name . '.json');
    }

    private function recordMaster(?string $subject, \Closure $progress): void
    {
        $progress($subject === null
            ? 'recording the master the control arm is copied from'
            : sprintf('recording the master for subject %s', $subject));
        $master = $this->masterDirectory($subject);
        Fs::remove($master);
        Fs::ensureDirectory(\dirname($master));
        $this->rsync($this->workspace, $master, sprintf('record the master of target %s', $this->name));
    }

    private function rsync(string $from, string $to, string $what): void
    {
        $result = $this->runner->run(
            ['rsync', '-a', '--delete', rtrim($from, '/') . '/', rtrim($to, '/') . '/'],
            $this->paths->root,
            $this->hostEnv(),
            900,
        );
        if (!$result->isSuccessful()) {
            throw new BenchException(sprintf(
                'could not %s: %s',
                $what,
                trim($result->stderr) ?: 'rsync failed',
            ));
        }
    }

    /**
     * Flushes the write-ahead log into the database file.
     *
     * Without it the freshly seeded pages and content are still in a side file,
     * and the copy taken as the pristine database is one that looks installed
     * and is empty — a failure that would surface as every case being wrong,
     * with nothing pointing at the cause.
     */
    private function checkpointSqlite(): void
    {
        $script = sprintf(
            '<?php $db = new PDO(%s); $db->exec("PRAGMA wal_checkpoint(TRUNCATE)");',
            var_export('sqlite:' . $this->containerDatabaseFile(), true),
        );
        $this->execOrFail(
            sprintf(
                'echo %s | base64 -d > .t3-checkpoint.php && php .t3-checkpoint.php && rm -f .t3-checkpoint.php',
                base64_encode($script),
            ),
            'checkpointing the database',
        );
    }

    /**
     * The database path as the configuration states it — which is the path
     * inside the container, because that is where TYPO3 ran when it wrote it.
     */
    private function configuredDatabasePath(): string
    {
        $settings = $this->workspace . '/config/system/settings.php';
        if (!is_file($settings)) {
            throw new BenchException(sprintf('target %s has no config/system/settings.php', $this->name));
        }
        /** @var array<string, mixed> $config */
        $config = require $settings;
        $path = $config['DB']['Connections']['Default']['path'] ?? null;
        if (!\is_string($path) || $path === '') {
            throw new BenchException(sprintf(
                'target %s is configured for sqlite but its settings.php names no database path',
                $this->name,
            ));
        }

        return $path;
    }

    /** The same file as the container sees it. */
    private function containerDatabaseFile(): string
    {
        $path = $this->configuredDatabasePath();

        return str_starts_with($path, '/') ? $path : self::CONTAINER_ROOT . '/' . $path;
    }

    /**
     * The same file as the host sees it.
     *
     * The docroot is a host directory bind-mounted at the container's document
     * root, so the two views differ only in their prefix — but the copy that
     * makes reset instant happens on the host, and a container path there is a
     * file that does not exist.
     */
    private function liveDatabaseFile(): string
    {
        $path = $this->configuredDatabasePath();
        if (str_starts_with($path, self::CONTAINER_ROOT . '/')) {
            return $this->workspace . substr($path, \strlen(self::CONTAINER_ROOT));
        }

        return str_starts_with($path, '/') ? $path : $this->workspace . '/' . $path;
    }

    private function usesSqlite(): bool
    {
        return $this->database === 'sqlite';
    }

    public function exec(string $shell, array $env = [], int $timeoutSeconds = 120): ProcessResult
    {
        $script = "set -eu\n";
        foreach ($env as $key => $value) {
            $script .= sprintf("export %s=%s\n", $key, escapeshellarg($value));
        }
        $script .= $shell;

        return $this->runner->run(
            ['ddev', 'exec', 'bash', '-c', sprintf('echo %s | base64 -d | bash', base64_encode($script))],
            $this->workspace,
            $this->hostEnv(),
            $timeoutSeconds,
            input: '',
        );
    }

    public function execHost(string $shell, array $env = [], int $timeoutSeconds = 120): ProcessResult
    {
        return $this->runner->run(
            ['bash', '-c', $shell],
            $this->workspace,
            [...$this->hostEnv(), ...$env],
            $timeoutSeconds,
            input: '',
        );
    }

    public function describe(): array
    {
        $version = $this->exec('vendor/bin/typo3 --version 2>/dev/null | head -1', timeoutSeconds: 60);
        $head = $this->runner->run(['git', 'rev-parse', 'HEAD'], $this->workspace, $this->hostEnv(), 15);

        return [
            'driver' => 'ddev-typo3',
            'workspace' => $this->workspace,
            'project_name' => $this->projectName,
            'site_url' => $this->siteUrl(),
            'typo3_constraint' => $this->typo3Constraint,
            'base_package' => $this->basePackage,
            'typo3_version' => $version->isSuccessful() ? trim($version->stdout) : null,
            'php_version' => $this->phpVersion,
            'revision' => $head->isSuccessful() ? trim($head->stdout) : null,
        ];
    }

    // -------------------------------------------------------------- setup steps

    /**
     * A fixture is `fixtures/<name>/package/` — the TYPO3 extension — plus an
     * optional `seed.sh` that fills in the live state cases interrogate. The
     * split keeps seed logic out of the shipped package while letting both
     * travel together and be reviewed as one thing.
     */
    private function stageFixtures(\Closure $progress): void
    {
        foreach ($this->fixtures as $fixture) {
            $source = $this->fixturePackageDir($fixture);
            $progress(sprintf('staging fixture %s', $fixture));
            Fs::mirror($source, $this->workspace . '/packages/' . $fixture);
        }
    }

    private function fixturePackageDir(string $fixture): string
    {
        $base = $this->paths->fixtures() . '/' . $fixture;
        if (is_dir($base . '/package')) {
            return $base . '/package';
        }
        throw new BenchException(sprintf(
            "fixture \"%s\" not found — expected the extension at %s/package/",
            $fixture,
            $base,
        ));
    }

    private function writeDdevConfig(\Closure $progress): void
    {
        $progress('configuring DDEV');
        $config = [
            'config',
            '--project-name=' . $this->projectName,
            '--project-type=typo3',
            '--docroot=' . $this->docroot,
            '--php-version=' . $this->phpVersion,
            '--webserver-type=apache-fpm',
            '--disable-upload-dirs-warning',
        ];
        if ($this->usesSqlite()) {
            // Nothing to run a database server for, and one container less to
            // start, wait for and keep healthy across a long sweep.
            $config[] = '--omit-containers=db';
        }
        $this->ddev($config);

        $mounts = $this->effectiveMounts();
        if ($mounts === []) {
            return;
        }

        $yaml = "services:\n    web:\n        environment:\n            - TYPO3_CONTEXT=Development/Ddev\n        volumes:\n";
        foreach ($mounts as $containerPath => $hostPath) {
            $resolved = $this->paths->external($hostPath);
            if (!is_dir($resolved)) {
                throw new BenchException(sprintf(
                    "target %s mounts %s, which does not exist.\n  Point it at a real checkout in bench.yaml (or bench.local.yaml).",
                    $this->name,
                    $resolved,
                ));
            }
            // Read-only on purpose: the target must never be able to modify the
            // thing it is measuring.
            $yaml .= sprintf(
                "            - type: bind\n              source: %s\n              target: %s\n              read_only: true\n              consistency: cached\n",
                $resolved,
                $containerPath,
            );
        }
        Fs::write($this->workspace . '/.ddev/docker-compose.ext.yaml', $yaml);
    }

    private function installTypo3(\Closure $progress): void
    {
        $progress(sprintf('installing TYPO3 %s', $this->typo3Constraint));

        $composer = ['echo "{}" > composer.json'];
        $composer[] = sprintf('composer config extra.typo3/cms.web-dir %s', escapeshellarg($this->docroot));
        $composer[] = 'composer config --no-plugins allow-plugins.typo3/cms-composer-installers true';
        $composer[] = 'composer config --no-plugins allow-plugins.typo3/class-alias-loader true';
        foreach ($this->composerRepositories as $repoName => $path) {
            $composer[] = sprintf('composer config repositories.%s path %s', $repoName, escapeshellarg($path));
        }
        $packages = [sprintf("%s:'%s'", $this->basePackage, $this->typo3Constraint), ...$this->require];
        $composer[] = sprintf('composer req %s --no-progress -n', implode(' ', $packages));

        $this->execOrFail(implode(" \\\n && ", $composer), 'composer install', 1800);

        $progress('running TYPO3 setup');
        // TYPO3's own spelling for the driver, not doctrine's: `setup` accepts
        // mysqli, pdoMysql, postgres and sqlite, and rejects pdo_sqlite.
        $connection = $this->usesSqlite()
            ? '--driver=sqlite'
            : '--driver=mysqli --host=db --port=3306 --dbname=db --username=db --password=db';
        $setup = sprintf(
            'vendor/bin/typo3 setup -n %s'
            . ' --admin-username=admin --admin-user-password=%s --admin-email=admin@example.com'
            . ' --project-name=%s --server-type=apache --create-site=%s',
            $connection,
            escapeshellarg($this->adminPassword),
            escapeshellarg($this->projectTitle),
            escapeshellarg($this->siteUrl()),
        );
        $this->execOrFail($setup, 'typo3 setup', 900);

        $this->writeConfiguration();

        if ($this->additionalPhp !== []) {
            $contents = "<?php\n\n" . implode("\n", $this->additionalPhp) . "\n";
            $this->execOrFail(
                sprintf(
                    'mkdir -p config/system && echo %s | base64 -d > config/system/additional.php',
                    base64_encode($contents),
                ),
                'writing config/system/additional.php',
            );
        }

        $this->execOrFail('vendor/bin/typo3 extension:setup && vendor/bin/typo3 cache:flush', 'extension:setup', 600);
    }

    /**
     * Writes the configured TYPO3_CONF_VARS values into config/system/settings.php.
     *
     * Not `vendor/bin/typo3 configuration:set`: that command exists in TYPO3 13
     * and is gone in 14, and a target driver that depends on the CLI surface of
     * one major cannot build the next one. settings.php is a plain PHP array in
     * both, and writing it directly is the same operation with a stable
     * interface.
     *
     * Values arrive as strings from YAML and are coerced, because a setting
     * TYPO3 reads as an int has to be written as one.
     */
    private function writeConfiguration(): void
    {
        if ($this->configuration === []) {
            return;
        }

        $lines = [
            '<?php',
            "\$file = 'config/system/settings.php';",
            "\$settings = is_file(\$file) ? require \$file : [];",
            'if (!is_array($settings)) { $settings = []; }',
        ];

        foreach ($this->configuration as $path => $value) {
            $keys = array_values(array_filter(explode('/', trim($path, '/')), static fn (string $k): bool => $k !== ''));
            if ($keys === []) {
                continue;
            }
            $accessor = '';
            foreach ($keys as $key) {
                $accessor .= '[' . var_export($key, true) . ']';
            }
            $lines[] = sprintf('$settings%s = %s;', $accessor, var_export(self::coerce($value), true));
        }

        $lines[] = 'file_put_contents($file, "<?php" . PHP_EOL . PHP_EOL . "return " . var_export($settings, true) . ";" . PHP_EOL);';

        $this->execOrFail(
            sprintf(
                'echo %s | base64 -d > .t3-settings.php && php .t3-settings.php && rm -f .t3-settings.php',
                base64_encode(implode("\n", $lines) . "\n"),
            ),
            'writing config/system/settings.php',
        );
    }

    /** YAML gives strings; TYPO3 wants the type the setting is actually declared as. */
    private static function coerce(string $value): string|int|bool|float
    {
        if (strtolower($value) === 'true') {
            return true;
        }
        if (strtolower($value) === 'false') {
            return false;
        }
        if ((string)(int)$value === $value) {
            return (int)$value;
        }
        if (is_numeric($value)) {
            return (float)$value;
        }

        return $value;
    }

    private function installFixtures(\Closure $progress): void
    {
        foreach ($this->fixtures as $fixture) {
            $progress(sprintf('installing fixture %s', $fixture));
            $manifest = $this->workspace . '/packages/' . $fixture . '/composer.json';
            if (!is_file($manifest)) {
                throw new BenchException(sprintf('fixture %s has no composer.json', $fixture));
            }
            $packageName = (string)(json_decode(Fs::read($manifest), true)['name'] ?? '');
            if ($packageName === '') {
                throw new BenchException(sprintf('fixture %s declares no package name', $fixture));
            }
            $this->execOrFail(sprintf(
                'composer config repositories.%s path packages/%s && composer req %s --no-progress -n'
                . ' && vendor/bin/typo3 extension:setup && vendor/bin/typo3 cache:flush',
                $fixture,
                $fixture,
                escapeshellarg($packageName . ":*@dev"),
            ), sprintf('installing fixture %s', $fixture), 900);

            if (!$this->restoreFixtureDatabase($fixture, $progress)) {
                $this->seedFixture($fixture, $progress);
            }
        }
    }

    /**
     * Installs the fixture's committed database, if it ships one.
     *
     * A database file is a fixture like any other: it states the live state
     * exactly, byte for byte, instead of describing a procedure that produces
     * it. Seeding is a script that can half-succeed — and did, silently, for
     * two of its statements — while a file either is there or is not.
     *
     * It is bound to a TYPO3 major, because it carries that version's schema,
     * so it is stored per target and a missing one falls back to seeding rather
     * than failing. `bench fixture:capture` writes it from a seeded target.
     */
    private function restoreFixtureDatabase(string $fixture, \Closure $progress): bool
    {
        $file = $this->fixtureDatabaseFile($fixture);
        if (!$this->usesSqlite() || !is_file($file)) {
            return false;
        }

        $progress(sprintf('installing the committed database of fixture %s', $fixture));
        $live = $this->liveDatabaseFile();
        Fs::ensureDirectory(\dirname($live));
        foreach (['', '-wal', '-shm', '-journal'] as $suffix) {
            if (is_file($live . $suffix)) {
                unlink($live . $suffix);
            }
        }
        if (!copy($file, $live)) {
            throw new BenchException(sprintf('could not install the database of fixture %s', $fixture));
        }
        $this->exec('vendor/bin/typo3 cache:flush', timeoutSeconds: 120);

        return true;
    }

    /** Where a fixture keeps its prepared database for this target. */
    public function fixtureDatabaseFile(string $fixture): string
    {
        return sprintf('%s/%s/database/%s.sqlite', $this->paths->fixtures(), $fixture, $this->name);
    }

    /** @return list<string> */
    public function fixtureNames(): array
    {
        return $this->fixtures;
    }

    /** Copies the target's current database out as the fixture's committed one. */
    public function captureFixtureDatabase(string $fixture): string
    {
        if (!$this->usesSqlite()) {
            throw new BenchException(sprintf(
                'target %s does not use a file database, so there is nothing to capture',
                $this->name,
            ));
        }
        $this->checkpointSqlite();
        $destination = $this->fixtureDatabaseFile($fixture);
        Fs::ensureDirectory(\dirname($destination));
        if (!copy($this->liveDatabaseFile(), $destination)) {
            throw new BenchException(sprintf('could not capture the database of fixture %s', $fixture));
        }

        return $destination;
    }

    /**
     * Runs the fixture's seed script inside the target.
     *
     * Seeding is a separate step from installing because it writes live state —
     * pages, content, site configuration — that the extension alone does not
     * carry, and that several cases are only meaningful against. The script is
     * copied in rather than mounted so it is visible to the container
     * regardless of how the bind mount behaves.
     */
    private function seedFixture(string $fixture, \Closure $progress): void
    {
        $seed = $this->paths->fixtures() . '/' . $fixture . '/seed.sh';
        if (!is_file($seed)) {
            return;
        }

        $progress(sprintf('seeding fixture %s', $fixture));
        $inWorkspace = $this->workspace . '/.t3-import.sh';
        Fs::write($inWorkspace, Fs::read($seed));

        // The seeder is staged next to the project so the seed can install it
        // for the length of its run; it is build-time tooling and must not be
        // in a target anything is measured against.
        $seederSource = $this->paths->fixtures() . '/' . $fixture . '/seeder';
        if (is_dir($seederSource)) {
            Fs::mirror($seederSource, $this->workspace . '/.t3-import');
        }

        $result = $this->exec('bash .t3-import.sh', [
            'BENCH_TARGET' => $this->name,
            'BENCH_SITE_URL' => $this->siteUrl(),
            'BENCH_PROJECT_NAME' => $this->projectName,
            'BENCH_FIXTURE' => $fixture,
            'BENCH_SEEDER_SOURCE' => self::CONTAINER_ROOT . '/.t3-import',
        ], 900);
        Fs::remove($this->workspace . '/.t3-import');
        Fs::remove($inWorkspace);

        if (!$result->isSuccessful()) {
            throw new BenchException(sprintf(
                "seeding fixture %s failed\n%s",
                $fixture,
                trim(substr($result->stderr ?: $result->stdout, -2000)),
            ));
        }
    }

    private function runPostInstall(\Closure $progress): void
    {
        foreach ($this->postInstall as $index => $shell) {
            $progress(sprintf('post-install step %d', $index + 1));
            $this->execOrFail($shell, sprintf('post_install[%d]', $index), 900);
        }
    }

    private function initialiseGit(\Closure $progress): void
    {
        $progress('initialising git for per-run reset');
        Fs::write($this->workspace . '/.gitignore', implode("\n", [
            '/vendor/',
            '/public/_assets/',
            '/public/fileadmin/_processed_/',
            '/public/index.php',
            '/public/typo3',
            '/var/',
            '',
        ]));
        $this->runner->run(['git', 'init', '-q'], $this->workspace, $this->hostEnv(), 60);
        $this->commitAll('Initial project state');
    }

    /**
     * The state the agent is about to be shown, committed.
     *
     * The message is ordinary project bookkeeping on purpose: it is in
     * `git log` where an agent can read it, and "before the run" would say what
     * this repository spends everything else concealing.
     */
    public function markState(): void
    {
        $this->commitAll('Sync working state');
    }

    /**
     * Everything the agent changed, as a patch.
     *
     * Untracked files are staged first so a new file shows as an addition
     * rather than as nothing at all — an agent that creates a class and never
     * edits one would otherwise produce an empty diff. The index is left staged
     * because the next reset restores the workspace wholesale anyway.
     *
     * Capped: a patch is a record that gets committed, and an agent that
     * rewrites a generated file can produce megabytes of it. What survives the
     * cap is the beginning, which is where the interesting change usually is,
     * and the truncation says so in the file.
     */
    public function diffSinceMark(): ?string
    {
        $this->runner->run(['git', 'add', '-A'], $this->workspace, $this->hostEnv(), 300);
        $result = $this->runner->run(
            ['git', '--no-pager', 'diff', '--cached', '--no-color'],
            $this->workspace,
            $this->hostEnv(),
            300,
        );
        if (!$result->isSuccessful()) {
            return null;
        }

        $diff = $result->stdout;
        if ($diff === '') {
            return null;
        }

        $limit = 128 * 1024;

        return \strlen($diff) > $limit
            ? substr($diff, 0, $limit) . "\n... patch truncated at 128 kB\n"
            : $diff;
    }

    /**
     * A commit per state, so a subject master looks like a project where
     * someone installed a package — not like one with an uncommitted diff an
     * agent can read the experiment out of.
     */
    private function commitAll(string $message): void
    {
        $this->runner->run(['git', 'add', '-A'], $this->workspace, $this->hostEnv(), 300);
        $this->runner->run(
            ['git', '-c', 'user.email=dev@riverside.example', '-c', 'user.name=Riverside', 'commit', '-qm', $message],
            $this->workspace,
            $this->hostEnv(),
            300,
        );
    }

    /**
     * One master per subject, plus the base one the control arm starts from.
     *
     * Composer work happens here rather than per run: it is the slow half of
     * equipping an arm and it does not depend on the harness, so paying for it
     * once per subject keeps a reset at a fifth of a second. What is left for
     * run time is the subject's own `install` command, which writes agent
     * configuration and does depend on the harness.
     *
     * The workspace returns to the base state after each subject, so subjects
     * are never installed on top of one another.
     */
    private function recordSubjectMasters(\Closure $progress): void
    {
        $this->prepareSubjects(
            array_map(static fn (SubjectConfig $s): string => $s->name, $this->subjects),
            $progress,
        );
    }

    /** @param list<string> $names */
    public function prepareSubjects(array $names, \Closure $progress): void
    {
        $wanted = array_values(array_filter(
            $this->subjects,
            static fn (SubjectConfig $s): bool => \in_array($s->name, $names, true),
        ));
        $unknown = array_diff($names, array_map(static fn (SubjectConfig $s): string => $s->name, $wanted));
        if ($unknown !== []) {
            throw new BenchException(sprintf(
                'target %s knows nothing about subject(s) %s — only subjects a provision names are prepared',
                $this->name,
                implode(', ', $unknown),
            ));
        }
        if ($wanted === []) {
            return;
        }
        if (!is_dir($this->masterDirectory())) {
            throw new BenchException(sprintf(
                'target %s has no base master to install into — run `bench target:setup %s` first',
                $this->name,
                $this->name,
            ));
        }

        // Always from the base, never from whatever the workspace happens to
        // hold: a subject installed on top of another one produces a master
        // that quietly equips an arm with two tools.
        $this->rsync(
            $this->masterDirectory(),
            $this->workspace,
            sprintf('return target %s to its base state', $this->name),
        );

        foreach ($wanted as $subject) {
            $progress(sprintf('installing subject %s', $subject->name));
            $this->installSubject($subject);
            $this->commitAll(sprintf('Install %s', implode(' ', $subject->requirements())));

            if ($this->usesSqlite()) {
                $this->checkpointSqlite();
            }
            $this->recordMaster($subject->name, $progress);

            $this->rsync(
                $this->masterDirectory(),
                $this->workspace,
                sprintf('return target %s to its base state', $this->name),
            );
        }
    }

    private function installSubject(SubjectConfig $subject): void
    {
        $steps = [];
        $repository = $subject->pathRepository();
        if ($repository !== null) {
            $steps[] = sprintf(
                'composer config repositories.subject-%s path %s',
                $subject->name,
                escapeshellarg($repository),
            );
        }
        $steps[] = sprintf(
            'composer req %s%s --no-progress -n',
            $subject->dev ? '--dev ' : '',
            implode(' ', array_map(escapeshellarg(...), $subject->requirements())),
        );
        $steps[] = 'vendor/bin/typo3 extension:setup';
        $steps[] = 'vendor/bin/typo3 cache:flush';

        $this->execOrFail(
            implode(" \\\n && ", $steps),
            sprintf('installing subject %s', $subject->name),
            1800,
        );
    }

    /**
     * DDEV mounts, the target's own plus one per subject that comes from a
     * checkout: Composer resolves a path repository inside the container, so
     * the checkout has to be visible in there.
     *
     * @return array<string, string>
     */
    private function effectiveMounts(): array
    {
        $mounts = $this->mounts;
        foreach ($this->subjects as $subject) {
            if ($subject->path !== null) {
                $mounts[$subject->mountPoint()] = $subject->path;
            }
        }

        return $mounts;
    }

    // -------------------------------------------------------------- primitives

    /** @param list<string> $args */
    private function ddev(array $args, bool $allowFailure = false): ProcessResult
    {
        $result = $this->runner->run(['ddev', ...$args], $this->workspace, $this->hostEnv(), 1800, input: '');
        if (!$allowFailure && !$result->isSuccessful()) {
            throw new BenchException(sprintf(
                "ddev %s failed in %s\n%s",
                implode(' ', $args),
                $this->workspace,
                trim($result->stderr ?: $result->stdout),
            ));
        }

        return $result;
    }

    private function execOrFail(string $shell, string $what, int $timeoutSeconds = 300): void
    {
        $result = $this->exec($shell, timeoutSeconds: $timeoutSeconds);
        if (!$result->isSuccessful()) {
            throw new BenchException(sprintf(
                "%s failed in target %s\n%s",
                $what,
                $this->name,
                trim(substr($result->stderr ?: $result->stdout, -2000)),
            ));
        }
    }

    /** @return array<string, string> */
    private function hostEnv(): array
    {
        // ddev and git need the real HOME: the project registry and the docker
        // context live there. The sandbox applies to agents, not to the tooling
        // that builds the target.
        return array_filter([
            'PATH' => getenv('PATH') ?: '',
            'HOME' => getenv('HOME') ?: '',
            'USER' => getenv('USER') ?: '',
            'DOCKER_HOST' => getenv('DOCKER_HOST') ?: '',
        ], static fn (string $v): bool => $v !== '');
    }

    private function hasBinary(string $binary): bool
    {
        return $this->runner->run(
            ['sh', '-c', 'command -v ' . escapeshellarg($binary)],
            sys_get_temp_dir(),
            ['PATH' => getenv('PATH') ?: ''],
            10,
        )->isSuccessful();
    }
}
