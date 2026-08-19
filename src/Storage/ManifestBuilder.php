<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Storage;

use TYPO3\McpBench\Config\Arm;
use TYPO3\McpBench\Config\BenchConfig;
use TYPO3\McpBench\Config\SubjectVersions;
use TYPO3\McpBench\Runner\SweepPlan;
use TYPO3\McpBench\Sandbox\ProcessRunner;
use TYPO3\McpBench\Support\BenchException;
use TYPO3\McpBench\Support\Paths;
use TYPO3\McpBench\Target\TargetFactory;
use TYPO3\McpBench\Sandbox\Sandbox;

/**
 * Records what was measured, in enough detail to explain a difference later.
 *
 * A benchmark tracked over time lives or dies on this: two runs a month apart
 * that differ only in a number are useless unless you can tell whether the MCP
 * server improved, the model changed underneath you, or the target was rebuilt.
 * So every checkout named by a `version_ref` is resolved to a commit, every
 * target is asked to describe itself, and the harness versions are recorded as
 * the CLIs report them.
 */
final readonly class ManifestBuilder
{
    public function __construct(
        private BenchConfig $config,
        private TargetFactory $targets,
        private Paths $paths,
        private SubjectVersions $versions,
        private ProcessRunner $runner = new ProcessRunner(),
    ) {}

    /** @return array<string, mixed> */
    public function build(SweepPlan $plan, RunHandle $run): array
    {
        $targets = $this->targetDescriptions($plan);
        $subjects = $this->subjects($plan);
        $fixtures = $this->fixtureDigests($plan);

        return [
            'run_id' => $run->id,
            'label' => $plan->label,
            'started_at' => $run->startedAt->format(\DateTimeInterface::ATOM),
            'config_file' => $this->config->sourceFile,
            // The suite is what a reader compares tables by; the fingerprint is
            // what decides whether they may be compared. Both, because a name
            // without a digest is a claim and a digest without a name is a hash.
            'suite' => [
                'name' => $plan->suite,
                'partial' => $plan->partial,
                'description' => ($this->config->suites[$plan->suite] ?? null)?->description,
            ],
            'reps' => $plan->reps,
            'planned_runs' => $plan->totalRuns(),
            'cases' => array_map(static fn ($c): array => $c->toArray(), $plan->cases),
            'arms' => array_map(static fn (Arm $a): array => $a->toArray(), $plan->arms),
            'matrix' => [
                'harnesses' => $this->distinct($plan->arms, static fn (Arm $a): string => $a->harness->name),
                'models' => $this->distinct($plan->arms, static fn (Arm $a): string => $a->model->name),
                'provisions' => $this->distinct($plan->arms, static fn (Arm $a): string => $a->provision->name),
                'targets' => $this->distinct($plan->arms, static fn (Arm $a): string => $a->target->name),
            ],
            'models' => $this->models($plan),
            'mcp_servers' => $this->mcpServers($plan),
            'skill_sets' => $this->skillSets($plan),
            'provisions' => $this->provisions($plan),
            'subjects' => $subjects,
            'targets' => $targets,
            // Beside the target rather than inside its description: the
            // description is what the targets digest is taken over, so a key
            // added there would split this suite from every run recorded
            // before it over a fact that changed nothing about the experiment.
            'fixtures' => $fixtures,
            'harness_versions' => $this->harnessVersions($plan),
            'harness_policy' => $this->harnessPolicy($plan),
            'judge' => $this->judge(),
            'host' => [
                'php' => \PHP_VERSION,
                'os' => php_uname('s') . ' ' . php_uname('r'),
                'hostname' => gethostname() ?: null,
                // Whether an agent could read the machine's process table, and
                // through it the sweep's own command line. A result that cannot
                // say whether its agents knew they were being measured is worth
                // less than one that says they could.
                'isolated_processes' => Sandbox::isolatesProcesses(),
            ],
            // Last, and the first thing a reviewer should read: what has to be
            // equal before these rows may join anyone else's.
            'fingerprint' => $this->fingerprint($plan, $targets, $fixtures)->toArray(),
        ];
    }

    /**
     * The tools under test, at the version that was actually installed.
     *
     * A checkout reports its commit; a published package reports the version
     * Composer resolved, read out of the master that arm starts from rather
     * than out of the constraint, because "^0.3" is not an answer to "which one
     * did you measure".
     *
     * @return array<string, mixed>
     */
    private function subjects(SweepPlan $plan): array
    {
        $out = [];
        foreach ($plan->arms as $arm) {
            $name = $arm->provision->subject;
            if ($name === null || isset($out[$name])) {
                continue;
            }
            $subject = $this->config->subject($name);
            $out[$name] = [
                'source' => $subject->path !== null ? 'checkout' : 'package',
                'package' => $subject->package,
                'constraint' => $subject->version,
                'install' => $subject->install,
                'version' => $this->versions->of($subject, $arm->target->name),
            ];
        }

        return $out;
    }

    /**
     * @param array<string, mixed>  $targets
     * @param array<string, string> $fixtures
     */
    private function fingerprint(SweepPlan $plan, array $targets, array $fixtures): Fingerprint
    {
        $cases = [];
        foreach ($plan->cases as $case) {
            // `$case->file` is the full path; `toArray()` is what shortens it to
            // a basename for the manifest. Rebuilding a path from the short form
            // hits nothing, and a digest over a row of nulls changes only when a
            // case id changes — which is a fingerprint that reports agreement
            // between two different sets of questions.
            if (!is_file($case->file)) {
                throw new BenchException(sprintf('case %s has no readable file at %s', $case->id, $case->file));
            }
            $cases[$case->id] = hash_file('sha256', $case->file);
        }

        // Paths and git revisions are per machine even when the content is
        // identical, so they are stripped rather than hashed — otherwise every
        // contributor's target would look like a different experiment.
        $comparableTargets = [];
        foreach ($targets as $name => $description) {
            $comparable = \is_array($description) ? $description : [];
            unset($comparable['workspace'], $comparable['revision'], $comparable['site_url']);
            $comparableTargets[$name] = $comparable;
        }

        // Subjects are absent for the same reason model and harness are: one
        // contributor measures dev-companion, another ai-mate, and their rows
        // belong in the same table precisely because they differ there. Which
        // version produced which number is recorded per row instead.
        return new Fingerprint([
            'cases' => Fingerprint::digestOf($cases),
            'fixtures' => Fingerprint::digestOf($fixtures),
            'targets' => Fingerprint::digestOf($comparableTargets),
        ]);
    }

    /**
     * Every file of every fixture a target installs, hashed per fixture.
     *
     * The fixture is the world the questions are asked about. A changed TCA
     * label moves what a lookup case is scored against, and merging rows from
     * before and after would average two different questions.
     *
     * Kept per fixture rather than reduced straight to the fingerprint part,
     * because a digest that names nothing tells a reader which world was used
     * only if they already know.
     *
     * @return array<string, string>
     */
    private function fixtureDigests(SweepPlan $plan): array
    {
        $digests = [];
        foreach ($plan->arms as $arm) {
            foreach ((array)($arm->target->options['fixtures'] ?? []) as $fixture) {
                $name = (string)$fixture;
                if (isset($digests[$name])) {
                    continue;
                }
                $digests[$name] = $this->directoryDigest($this->paths->fixtures() . '/' . $name . '/package');
            }
        }

        return $digests;
    }

    private function directoryDigest(string $directory): string
    {
        if (!is_dir($directory)) {
            return 'missing';
        }

        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
        );
        /** @var \SplFileInfo $file */
        foreach ($iterator as $file) {
            if (!$file->isFile()) {
                continue;
            }
            $relative = substr($file->getPathname(), \strlen($directory) + 1);
            $files[$relative] = hash_file('sha256', $file->getPathname());
        }
        ksort($files);

        return Fingerprint::digestOf($files);
    }

    /** @return array<string, mixed> */
    private function models(SweepPlan $plan): array
    {
        $out = [];
        foreach ($plan->arms as $arm) {
            $out[$arm->model->name] = [
                'id' => $arm->model->id,
                'variant' => $arm->model->variant,
                'effort' => $arm->model->effort,
                'harnesses' => $arm->model->harnesses,
            ];
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function mcpServers(SweepPlan $plan): array
    {
        $out = [];
        foreach ($plan->arms as $arm) {
            foreach ($arm->provision->mcp as $name) {
                if (isset($out[$name])) {
                    continue;
                }
                $server = $this->config->mcpServer($name);
                $out[$name] = [
                    'transport' => $server->transport,
                    'command' => $server->command,
                    'url' => $server->url,
                    'revision' => $this->revisionOf($server->versionRef),
                ];
            }
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function skillSets(SweepPlan $plan): array
    {
        $out = [];
        foreach ($plan->arms as $arm) {
            foreach ($arm->provision->skills as $name) {
                if (isset($out[$name])) {
                    continue;
                }
                $set = $this->config->skillSet($name);
                $out[$name] = [
                    'source' => $set->source,
                    'only' => $set->only,
                    'skills' => $this->skillNames($set->source, $set->only),
                    'revision' => $this->revisionOf($set->versionRef ?? $set->source),
                ];
            }
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function provisions(SweepPlan $plan): array
    {
        $out = [];
        foreach ($plan->arms as $arm) {
            $provision = $arm->provision;
            $out[$provision->name] = [
                'mcp' => $provision->mcp,
                'skills' => $provision->skills,
                'instructions' => array_keys($provision->instructions),
                'installer' => $provision->installer?->command,
                'is_control' => $provision->isControl(),
                'description' => $provision->description,
            ];
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function targetDescriptions(SweepPlan $plan): array
    {
        $out = [];
        foreach ($plan->arms as $arm) {
            if (isset($out[$arm->target->name])) {
                continue;
            }
            $out[$arm->target->name] = $this->targets->create($arm->target)->describe();
        }

        return $out;
    }

    /**
     * Who graded the answers a checker cannot grade.
     *
     * A judge is a measuring instrument, so a result has to name it. Two
     * contributors whose rows are otherwise mergeable can disagree about a
     * diagnosis case purely because one graded with a flash model and the other
     * with a frontier one, and nothing else in the manifest would say so.
     *
     * @return array<string, mixed>
     */
    private function judge(): array
    {
        $judge = $this->config->judge;
        if (!$judge->enabled) {
            return ['enabled' => false];
        }

        $name = $judge->model ?? array_key_first($this->config->models);
        $model = $name !== null ? $this->config->models[$name] ?? null : null;

        return [
            'enabled' => true,
            'model' => $name,
            'model_id' => $model?->id,
            'variant' => $model?->variant,
            'effort' => $model?->effort,
            'harness' => $judge->harness ?? $model?->harnesses[0] ?? array_key_first($this->config->harnesses),
        ];
    }

    /**
     * What each harness was allowed to reach.
     *
     * "The agent could search the web" is part of what a number means, and it
     * is the kind of setting that changes quietly between runs. Recording the
     * native config fragment and the sandbox doors alongside the result is what
     * lets a later reader tell two runs apart that otherwise look comparable.
     *
     * @return array<string, mixed>
     */
    private function harnessPolicy(SweepPlan $plan): array
    {
        $out = [];
        foreach ($plan->arms as $arm) {
            $harness = $arm->harness;
            $out[$harness->name] = [
                'config' => $harness->config,
                'args' => $harness->extraArgs,
                'inherit_env' => $harness->sandbox->inheritEnv,
                'linked_credentials' => array_keys($harness->sandbox->link),
            ];
        }

        return $out;
    }

    /** @return array<string, string> */
    private function harnessVersions(SweepPlan $plan): array
    {
        $out = [];
        foreach ($plan->arms as $arm) {
            $name = $arm->harness->name;
            if (isset($out[$name])) {
                continue;
            }
            $result = $this->runner->run(
                [$arm->harness->bin, '--version'],
                sys_get_temp_dir(),
                ['PATH' => getenv('PATH') ?: '', 'HOME' => getenv('HOME') ?: ''],
                20,
            );
            $out[$name] = $result->isSuccessful() ? trim(strtok($result->stdout, "\n") ?: '') : 'unknown';
        }

        return $out;
    }

    /**
     * @param list<string> $only
     *
     * @return list<string>
     */
    private function skillNames(string $source, array $only): array
    {
        if ($only !== []) {
            return $only;
        }
        $names = [];
        foreach (glob($source . '/*', \GLOB_ONLYDIR) ?: [] as $dir) {
            $names[] = basename($dir);
        }

        return $names;
    }

    private function revisionOf(?string $path): ?string
    {
        if ($path === null || !is_dir($path)) {
            return null;
        }
        $result = $this->runner->run(
            ['git', 'rev-parse', 'HEAD'],
            $path,
            ['PATH' => getenv('PATH') ?: '', 'HOME' => getenv('HOME') ?: ''],
            15,
        );

        return $result->isSuccessful() ? trim($result->stdout) : null;
    }

    /**
     * @param list<Arm>            $arms
     * @param \Closure(Arm): string $extract
     *
     * @return list<string>
     */
    private function distinct(array $arms, \Closure $extract): array
    {
        $values = [];
        foreach ($arms as $arm) {
            $values[$extract($arm)] = true;
        }

        return array_keys($values);
    }
}
