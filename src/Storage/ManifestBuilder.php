<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Storage;

use TYPO3\McpBench\Config\Arm;
use TYPO3\McpBench\Config\BenchConfig;
use TYPO3\McpBench\Runner\SweepPlan;
use TYPO3\McpBench\Sandbox\ProcessRunner;
use TYPO3\McpBench\Target\TargetFactory;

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
        private ProcessRunner $runner = new ProcessRunner(),
    ) {}

    /** @return array<string, mixed> */
    public function build(SweepPlan $plan, RunHandle $run): array
    {
        return [
            'run_id' => $run->id,
            'label' => $plan->label,
            'started_at' => $run->startedAt->format(\DateTimeInterface::ATOM),
            'config_file' => $this->config->sourceFile,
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
            'targets' => $this->targetDescriptions($plan),
            'harness_versions' => $this->harnessVersions($plan),
            'harness_policy' => $this->harnessPolicy($plan),
            'host' => [
                'php' => \PHP_VERSION,
                'os' => php_uname('s') . ' ' . php_uname('r'),
                'hostname' => gethostname() ?: null,
            ],
        ];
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
