<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Harness\Adapter;

use TYPO3\McpBench\Config\HarnessConfig;
use TYPO3\McpBench\Config\McpServerConfig;
use TYPO3\McpBench\Harness\AgentRequest;
use TYPO3\McpBench\Harness\AgentResult;
use TYPO3\McpBench\Harness\HarnessAdapter;
use TYPO3\McpBench\Harness\ProvisionPlan;
use TYPO3\McpBench\Sandbox\ProcessRunner;
use TYPO3\McpBench\Sandbox\Sandbox;
use TYPO3\McpBench\Support\Fs;
use TYPO3\McpBench\Support\Json;

/**
 * Drives `opencode run`.
 *
 * opencode reads its MCP servers and skills from the project itself —
 * `opencode.json` and `.agents/skills/` — and offers no per-invocation config
 * flag, so an arm is expressed entirely by what sits in the workspace. That is
 * also why the sandboxed HOME matters more here than for other harnesses: with
 * no `--strict-mcp-config` equivalent, a globally registered MCP server would
 * otherwise silently equip the control arm.
 *
 * Model selection goes through `-m provider/model` with `--variant` for
 * reasoning effort; anything else a model needs (provider endpoints, per-model
 * options) is a native config fragment declared in bench.yaml and merged into
 * the generated `opencode.json`.
 */
final readonly class OpencodeAdapter implements HarnessAdapter
{
    private const SKILLS_DIR = '.agents/skills';

    public function __construct(
        private ProcessRunner $runner = new ProcessRunner(),
    ) {}

    public function name(): string
    {
        return 'opencode';
    }

    public function unavailableReason(HarnessConfig $harness): ?string
    {
        $bin = $harness->bin;
        $which = (new ProcessRunner())->run(['sh', '-c', 'command -v ' . escapeshellarg($bin)], sys_get_temp_dir(), ['PATH' => getenv('PATH') ?: ''], 10);

        return $which->isSuccessful() ? null : sprintf('"%s" is not on PATH', $bin);
    }

    public function artefactPaths(): array
    {
        return ['opencode.json', 'opencode.jsonc', '.opencode', '.agents', 'AGENTS.md'];
    }

    public function provision(ProvisionPlan $plan, HarnessConfig $harness, string $workspace): array
    {
        $written = [];

        $config = $harness->config;
        $config['$schema'] ??= 'https://opencode.ai/config.json';

        $mcp = [];
        foreach ($plan->mcpServers as $server) {
            $mcp[$server->name] = $this->mcpEntry($server);
        }
        // An empty `mcp` block is written deliberately: it states that the
        // control arm has no servers, rather than leaving it to whatever
        // opencode might otherwise pick up. Cast to an object so an empty one
        // encodes as `{}` — opencode rejects `[]` as a schema violation and
        // refuses to start, which would look like a model failure.
        $config['mcp'] = (object)[...($config['mcp'] ?? []), ...$mcp];

        Fs::write($workspace . '/opencode.json', Json::encode($config, pretty: true) . "\n");
        $written[] = 'opencode.json';

        foreach ($plan->skillSets as $skillSet) {
            $written = [...$written, ...$this->copySkills($skillSet->source, $skillSet->only, $workspace . '/' . self::SKILLS_DIR)];
        }

        foreach ($plan->instructions as $destination => $source) {
            Fs::write($workspace . '/' . ltrim($destination, '/'), Fs::read($source));
            $written[] = $destination;
        }

        return $written;
    }

    public function invoke(AgentRequest $request, HarnessConfig $harness): AgentResult
    {
        $command = [$harness->bin, 'run', '--format', 'json', '--auto'];
        // `--pure` keeps third-party opencode plugins out of the measurement;
        // they are host state, not part of what is under test.
        $command[] = '--pure';
        if ($request->arm->model->id !== '') {
            $command[] = '-m';
            $command[] = $request->arm->model->id;
        }
        if ($request->arm->model->variant !== null) {
            $command[] = '--variant';
            $command[] = $request->arm->model->variant;
        }
        foreach ($harness->extraArgs as $arg) {
            $command[] = $arg;
        }
        $command[] = $request->prompt;

        $result = $this->runner->run(
            // In its own PID namespace where the machine has them: a `ps` from
            // inside otherwise reads the sweep's command line, and that names
            // every arm of the comparison.
            command: Sandbox::wrap($command),
            workingDirectory: $request->workspace,
            env: [...$request->sandbox->env, ...$harness->env],
            timeoutSeconds: $request->timeoutSeconds,
            stdoutFile: $request->streamFile,
            stderrFile: $request->stderrFile,
            idleTimeoutSeconds: $request->idleTimeoutSeconds,
        );

        // Attribute MCP tool names against the servers actually attached,
        // which is the only list that exists when an installer chose them.
        $parsed = (new OpencodeStreamParser())->parse($request->streamFile, $request->attachedServers);

        if ($parsed->turns === 0) {
            return AgentResult::failure(
                $result->failureReason() ?? 'opencode emitted no step_finish events',
                $result->durationMs,
                $request->streamFile,
            );
        }

        return new AgentResult(
            answer: $parsed->answer,
            toolCalls: $parsed->toolCalls,
            usage: $parsed->usage,
            turns: $parsed->turns,
            // opencode's event timestamps cover the model exchange only; the
            // wall clock is what a user actually waits for.
            durationMs: $result->durationMs,
            failed: $result->timedOut,
            // The process knows whether it was cut for going too long or for
            // going quiet; flattening both to "timeout" throws away the half
            // that says which one to fix.
            error: $result->timedOut ? $result->failureReason() : null,
            streamFile: $request->streamFile,
            toolOutputs: $parsed->toolOutputs,
        );
    }

    /**
     * No: the walk is bounded by the project root.
     *
     *   H.up({targets: ["AGENTS.md"], start: <cwd>, stop: <project root>})
     *
     * A target is its own git repository — `target:setup` initialises one for
     * the history the agent sees — so the project root is the workspace and the
     * walk never leaves it. The one other source is `<config>/AGENTS.md`, which
     * resolves inside the sandboxed XDG config and is therefore empty.
     */
    public function readsInstructionsAboveWorkspace(): bool
    {
        return false;
    }

    public function attachedMcpServers(string $workspace, Sandbox $sandbox, HarnessConfig $harness): array
    {
        $file = $workspace . '/opencode.json';
        if (!is_file($file)) {
            return [];
        }
        $config = Json::readFile($file);
        $servers = [];
        foreach ((array)($config['mcp'] ?? []) as $name => $entry) {
            if (\is_array($entry) && ($entry['enabled'] ?? true) !== false) {
                $servers[] = (string)$name;
            }
        }

        return $servers;
    }

    /** @return array<string, mixed> */
    private function mcpEntry(McpServerConfig $server): array
    {
        if ($server->transport === McpServerConfig::TRANSPORT_HTTP) {
            return array_filter([
                'type' => 'remote',
                'enabled' => true,
                'url' => $server->url,
                'headers' => $server->headers ?: null,
            ], static fn ($v): bool => $v !== null);
        }

        return array_filter([
            'type' => 'local',
            'enabled' => true,
            'command' => $server->command,
            'environment' => $server->env ?: null,
        ], static fn ($v): bool => $v !== null);
    }

    /**
     * @param list<string> $only
     *
     * @return list<string>
     */
    private function copySkills(string $source, array $only, string $destination): array
    {
        $written = [];
        if ($only === []) {
            Fs::mirror($source, $destination);

            return [self::SKILLS_DIR];
        }
        foreach ($only as $skill) {
            $from = $source . '/' . $skill;
            if (is_dir($from)) {
                Fs::mirror($from, $destination . '/' . $skill);
                $written[] = self::SKILLS_DIR . '/' . $skill;
            }
        }

        return $written;
    }
}
