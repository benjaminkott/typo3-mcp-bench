<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Config;

use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;
use TYPO3\McpBench\Support\BenchException;
use TYPO3\McpBench\Support\Paths;

/**
 * Reads bench.yaml, overlays bench.local.yaml, and resolves `${...}` references.
 *
 * The local overlay exists so machine-specific paths and credentials never have
 * to be committed: it is deep-merged over the committed file, so a developer
 * can repoint one MCP checkout without forking the experiment definition.
 *
 * `imports:` splits the catalogue — what can be run — from the experiment
 * itself. An imported file is deep-merged in the order it is listed, and the
 * importing file wins over all of them, so bench.yaml can still pin one value
 * without copying the block it lives in. Imports are resolved before `vars:` is
 * read, so an imported file may use any `${...}` the experiment defines.
 *
 * Interpolation sources, in order: the `vars:` section, then the process
 * environment. An unresolved reference is an error rather than an empty string,
 * because an MCP command silently collapsing to `php /bin/...` would produce a
 * whole sweep of arms that quietly measure nothing.
 */
final readonly class ConfigLoader
{
    public function __construct(
        private Paths $paths,
    ) {}

    public function load(?string $file = null): BenchConfig
    {
        $file ??= $this->paths->configFile();
        if (!is_file($file)) {
            throw new BenchException(sprintf(
                "no configuration at %s\n  The experiment definition is committed as bench.yaml; restore it, or\n  point BENCH_CONFIG at another file.",
                $file,
            ));
        }

        $data = $this->withImports($this->parse($file), $file);
        $local = $this->paths->localConfigFile();
        if (is_file($local)) {
            $data = $this->deepMerge($data, $this->parse($local));
        }

        // Built in, so a committed config can name paths outside the
        // repository without hard-coding anyone's home directory.
        $vars = [
            'bench_root' => $this->paths->root,
            'bench_var' => $this->paths->var(),
        ];
        foreach ($data['vars'] ?? [] as $key => $value) {
            $vars[(string)$key] = \is_scalar($value) ? (string)$value : '';
        }
        unset($data['vars']);
        // A var may be written in terms of another (`${bench_root}/../repo` is
        // the normal way to name a sibling checkout without hard-coding a home
        // directory), so vars are resolved among themselves before anything
        // else is. Two passes settle any acyclic chain a config file has reason
        // to contain; a cycle stops here rather than looping.
        for ($pass = 0; $pass < 3; ++$pass) {
            $before = $vars;
            foreach ($vars as $key => $value) {
                $vars[$key] = (string)$this->interpolate($value, $vars);
            }
            if ($vars === $before) {
                break;
            }
        }
        $data = $this->interpolate($data, $vars);

        $root = Definition::of('bench', $data);
        $root->rejectUnknownKeys(['version', 'imports', 'harnesses', 'models', 'mcp', 'skills', 'subjects', 'provisions', 'targets', 'suites', 'matrix', 'run', 'judge']);

        $harnesses = [];
        foreach ($root->children('harnesses') as $name => $def) {
            $harnesses[$name] = HarnessConfig::fromDefinition($name, $def);
        }
        $models = [];
        foreach ($root->children('models') as $name => $def) {
            $models[$name] = ModelConfig::fromDefinition($name, $def);
        }
        $mcp = [];
        foreach ($root->children('mcp') as $name => $def) {
            $server = McpServerConfig::fromDefinition($name, $def);
            $mcp[$name] = new McpServerConfig(
                name: $server->name,
                transport: $server->transport,
                command: $server->command,
                url: $server->url,
                env: $server->env,
                headers: $server->headers,
                // Recorded per run so a result can be attributed to a revision
                // of the server rather than to the server in general.
                versionRef: $server->versionRef !== null ? $this->paths->external($server->versionRef) : null,
                description: $server->description,
            );
        }
        $skills = [];
        foreach ($root->children('skills') as $name => $def) {
            $set = SkillSetConfig::fromDefinition($name, $def);
            // Skill sources are usually a checkout outside the repository:
            // resolved so `..` segments do not survive into the manifest, but
            // not contained, because reading them never writes anything.
            $skills[$name] = new SkillSetConfig(
                name: $set->name,
                source: $this->paths->external($set->source),
                only: $set->only,
                versionRef: $set->versionRef !== null ? $this->paths->external($set->versionRef) : null,
                description: $set->description,
            );
        }
        $subjects = [];
        foreach ($root->children('subjects') as $name => $def) {
            $subject = SubjectConfig::fromDefinition($name, $def);
            // A checkout under test lives outside the repository by nature.
            // Resolved so `..` segments never reach a mount point or a
            // manifest, but not contained: the benchmark mounts it read-only
            // and never writes to it.
            // A repository resolves to the checkout it will be fetched into, so
            // everything downstream sees a plain path subject. Fetching happens
            // in SubjectCheckouts; nothing here touches the network.
            $path = $subject->needsCheckout()
                ? (new SubjectCheckouts($this->paths))->directoryFor($subject->name)
                : ($subject->path !== null ? $this->paths->external($subject->path) : null);

            $subjects[$name] = new SubjectConfig(
                name: $subject->name,
                path: $path,
                git: $subject->git,
                ref: $subject->ref,
                package: $subject->package,
                version: $subject->version,
                dev: $subject->dev,
                require: $subject->require,
                install: $subject->install,
                installEnv: $subject->installEnv,
                artefacts: $subject->artefacts,
                versionRef: $subject->needsCheckout()
                    ? $path
                    : ($subject->versionRef !== null ? $this->paths->external($subject->versionRef) : null),
                description: $subject->description,
                control: $subject->control,
            );
        }
        // Guaranteed rather than required. A config that forgets it would lose
        // its baseline quietly: arm pairing looks for a control and finds none,
        // and a sweep runs to the end measuring against nothing. Declaring it
        // among the subjects is still worth doing — it is what puts it in
        // `subject:list` with a description — but forgetting is not a trap.
        if (!isset($subjects['control'])) {
            $subjects = [
                'control' => new SubjectConfig(
                    name: 'control',
                    description: 'Nothing installed. The floor every other arm is measured against.',
                    control: true,
                ),
                ...$subjects,
            ];
        }

        $provisions = [];
        foreach ($root->children('provisions') as $name => $def) {
            $provisions[$name] = ProvisionConfig::fromDefinition($name, $def);
        }
        $provisions = $this->withDerivedProvisions($provisions, $subjects);
        $targets = [];
        foreach ($root->children('targets') as $name => $def) {
            $targets[$name] = TargetConfig::fromDefinition($name, $def);
        }

        $suites = [];
        foreach ($root->children('suites') as $name => $def) {
            $suites[$name] = SuiteConfig::fromDefinition($name, $def);
        }
        // Guaranteed for the same reason the control subject is: a config that
        // declares no suite still ran one, and a run whose manifest cannot name
        // what it asked is a row nobody can place.
        if (!isset($suites['full'])) {
            $suites = [
                'full' => new SuiteConfig('full', [], 'Every case defined in this repository.'),
                ...$suites,
            ];
        }

        $config = new BenchConfig(
            harnesses: $harnesses,
            models: $models,
            mcpServers: $mcp,
            skillSets: $skills,
            subjects: $subjects,
            provisions: $provisions,
            targets: $targets,
            suites: $suites,
            matrix: MatrixConfig::fromDefinition($root->child('matrix')),
            run: RunSettings::fromDefinition($root->child('run')),
            judge: JudgeSettings::fromDefinition($root->child('judge')),
            sourceFile: $file,
        );

        $this->assertReferencesResolve($config);

        return $config;
    }

    /**
     * A provision per subject, without anyone writing them.
     *
     * A provision is what an arm is equipped with, and a subject is a tool.
     * They are the same thing said twice: every entry would read `subject: <its
     * own name>`, which is configuration carrying no decision.
     *
     * That includes the control, which is the subject with no `source:` and
     * therefore nothing to install. It is not the absence of a subject — it is
     * the arm whose tool is nothing, and it belongs in the same list as the
     * others so there is one place that says what can be run.
     *
     * The concept survives because a provision can still be written by hand to
     * name MCP servers, skill sets or instruction files directly, which is how
     * an arm gets assembled from parts rather than from a package. A written
     * provision always wins over a derived one.
     *
     * @param array<string, ProvisionConfig> $provisions
     * @param array<string, SubjectConfig>   $subjects
     *
     * @return array<string, ProvisionConfig>
     */
    private function withDerivedProvisions(array $provisions, array $subjects): array
    {
        foreach ($subjects as $name => $subject) {
            if (isset($provisions[$name])) {
                continue;
            }
            $provisions[$name] = new ProvisionConfig(
                name: $name,
                // The control's provision names no subject, because "nothing
                // to install" and "no subject" are the same statement. It is
                // what lets the control arm need no special case in the runner.
                subject: $subject->isControl() ? null : $name,
                description: $subject->description,
            );
        }

        return $provisions;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function withImports(array $data, string $file): array
    {
        $imports = $data['imports'] ?? [];
        unset($data['imports']);
        if (!\is_array($imports) || $imports === []) {
            return $data;
        }

        $merged = [];
        foreach ($imports as $import) {
            if (!\is_string($import)) {
                throw new BenchException(sprintf('%s: every entry under `imports:` must be a path', basename($file)));
            }
            $path = $this->paths->resolve('imports', $import);
            if (!is_file($path)) {
                throw new BenchException(sprintf(
                    "%s imports %s, which does not exist.\n  Paths are relative to the repository root.",
                    basename($file),
                    $import,
                ));
            }
            $merged = $this->deepMerge($merged, $this->withImports($this->parse($path), $path));
        }

        // The importing file last: it names the experiment, and a value it
        // states itself is a deliberate override of the catalogue.
        return $this->deepMerge($merged, $data);
    }

    /** @return array<string, mixed> */
    private function parse(string $file): array
    {
        try {
            $parsed = Yaml::parseFile($file);
        } catch (ParseException $e) {
            throw new BenchException(sprintf('%s is not valid YAML: %s', $file, $e->getMessage()), previous: $e);
        }
        if (!\is_array($parsed)) {
            throw new BenchException(sprintf('%s must contain a mapping', $file));
        }

        /** @var array<string, mixed> $parsed */
        return $parsed;
    }

    /**
     * Maps merge key by key; lists are replaced wholesale. Replacing is the
     * behaviour you want for a list of MCP servers in an override — appending
     * would make it impossible to shorten one.
     *
     * @param array<string, mixed> $base
     * @param array<string, mixed> $overlay
     *
     * @return array<string, mixed>
     */
    private function deepMerge(array $base, array $overlay): array
    {
        foreach ($overlay as $key => $value) {
            $existing = $base[$key] ?? null;
            $base[$key] = \is_array($value) && \is_array($existing) && !array_is_list($value) && !array_is_list($existing)
                ? $this->deepMerge($existing, $value)
                : $value;
        }

        return $base;
    }

    /**
     * @param array<string, string> $vars
     */
    private function interpolate(mixed $value, array $vars): mixed
    {
        if (\is_array($value)) {
            $out = [];
            foreach ($value as $key => $item) {
                $out[$key] = $this->interpolate($item, $vars);
            }

            return $out;
        }
        if (!\is_string($value)) {
            return $value;
        }

        return preg_replace_callback('/\$\{([A-Za-z_][A-Za-z0-9_]*)\}/', static function (array $m) use ($vars): string {
            $name = $m[1];
            // `harness` is bound per arm, not per file — the provisioner substitutes it later.
            if ($name === 'harness') {
                return $m[0];
            }
            $resolved = $vars[$name] ?? getenv($name);
            if ($resolved === false || $resolved === '') {
                throw new BenchException(sprintf(
                    '${%s} is not defined — add it to the `vars:` section or export it in the environment',
                    $name,
                ));
            }

            return (string)$resolved;
        }, $value) ?? $value;
    }

    /** Fails fast on a matrix that names something the file does not define. */
    private function assertReferencesResolve(BenchConfig $config): void
    {
        foreach ($config->matrix->harnesses as $name) {
            $config->harness($name);
        }
        foreach ($config->matrix->models as $name) {
            $config->model($name);
        }
        foreach ($config->matrix->provisions as $name) {
            $config->provision($name);
        }
        foreach ($config->matrix->targets as $name) {
            $config->target($name);
        }
        foreach ($config->provisions as $provision) {
            foreach ($provision->mcp as $name) {
                $config->mcpServer($name);
            }
            foreach ($provision->skills as $name) {
                $config->skillSet($name);
            }
        }
        foreach ($config->models as $model) {
            foreach ($model->harnesses as $name) {
                $config->harness($name);
            }
        }
    }
}
