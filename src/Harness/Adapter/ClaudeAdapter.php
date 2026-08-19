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
 * Drives `claude -p` (Claude Code in print mode).
 *
 * Claude Code has the strongest isolation flags of the harnesses here, and this
 * adapter uses all of them: `--mcp-config` with `--strict-mcp-config` means the
 * arm's servers are the only servers, `--setting-sources project` keeps user
 * and local settings out, and `--no-session-persistence` stops runs from
 * accumulating history that would make later runs cheaper than earlier ones.
 *
 * The control arm is given an explicitly empty MCP config rather than no flag
 * at all — "zero servers, asserted" instead of "zero servers, hopefully".
 *
 * A subject's own `.mcp.json` is named alongside it when the installer wrote
 * one. Strictness is about where a server may come from, not about refusing the
 * configuration the package under test just produced: `--strict-mcp-config`
 * alone would discard it and the arm would be measured as an agent that never
 * reached the server it was equipped with. Naming the file explicitly also
 * skips the trust prompt a project-level config would otherwise raise, which a
 * non-interactive run cannot answer.
 */
final readonly class ClaudeAdapter implements HarnessAdapter
{
    private const SKILLS_DIR = '.claude/skills';
    private const MCP_CONFIG = '.bench-mcp.json';
    /** Claude Code's own project-level MCP config, which a subject's installer may write. */
    private const PROJECT_MCP_CONFIG = '.mcp.json';

    public function __construct(
        private ProcessRunner $runner = new ProcessRunner(),
    ) {}

    public function name(): string
    {
        return 'claude';
    }

    public function unavailableReason(HarnessConfig $harness): ?string
    {
        $which = (new ProcessRunner())->run(['sh', '-c', 'command -v ' . escapeshellarg($harness->bin)], sys_get_temp_dir(), ['PATH' => getenv('PATH') ?: ''], 10);

        return $which->isSuccessful() ? null : sprintf('"%s" is not on PATH', $harness->bin);
    }

    public function artefactPaths(): array
    {
        return [self::MCP_CONFIG, self::PROJECT_MCP_CONFIG, '.claude', 'CLAUDE.md'];
    }

    public function provision(ProvisionPlan $plan, HarnessConfig $harness, string $workspace): array
    {
        $written = [];

        $servers = [];
        foreach ($plan->mcpServers as $server) {
            $servers[$server->name] = $this->mcpEntry($server);
        }
        // Cast so a control arm writes `{"mcpServers": {}}` rather than an
        // array — "zero servers, asserted" is the point of the file.
        Fs::write($workspace . '/' . self::MCP_CONFIG, Json::encode(['mcpServers' => (object)$servers], pretty: true) . "\n");
        $written[] = self::MCP_CONFIG;

        if ($harness->config !== []) {
            Fs::write($workspace . '/.claude/settings.json', Json::encode($harness->config, pretty: true) . "\n");
            $written[] = '.claude/settings.json';
        }

        foreach ($plan->skillSets as $skillSet) {
            if ($skillSet->only === []) {
                Fs::mirror($skillSet->source, $workspace . '/' . self::SKILLS_DIR);
                $written[] = self::SKILLS_DIR;
                continue;
            }
            foreach ($skillSet->only as $skill) {
                if (is_dir($skillSet->source . '/' . $skill)) {
                    Fs::mirror($skillSet->source . '/' . $skill, $workspace . '/' . self::SKILLS_DIR . '/' . $skill);
                    $written[] = self::SKILLS_DIR . '/' . $skill;
                }
            }
        }

        foreach ($plan->instructions as $destination => $source) {
            Fs::write($workspace . '/' . ltrim($destination, '/'), Fs::read($source));
            $written[] = $destination;
        }

        return $written;
    }

    public function invoke(AgentRequest $request, HarnessConfig $harness): AgentResult
    {
        $command = [
            $harness->bin,
            '-p',
            '--output-format', 'stream-json',
            '--verbose',
            '--permission-mode', 'bypassPermissions',
            '--mcp-config', ...$this->mcpConfigFiles($request->workspace),
            '--strict-mcp-config',
            '--setting-sources', 'project',
            '--no-session-persistence',
        ];
        if ($request->arm->model->id !== '') {
            $command[] = '--model';
            $command[] = $request->arm->model->id;
        }
        if ($request->arm->model->effort !== null) {
            $command[] = '--effort';
            $command[] = $request->arm->model->effort;
        }
        if ($request->maxUsd !== null) {
            // Claude enforces this one, unlike opencode where it is advisory.
            $command[] = '--max-budget-usd';
            $command[] = (string)$request->maxUsd;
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

        $parsed = (new ClaudeStreamParser())->parse($request->streamFile, $request->attachedServers);

        if ($parsed->turns === 0 && $parsed->answer === '') {
            return AgentResult::failure(
                $result->failureReason() ?? ($parsed->error ?? 'claude produced no result event'),
                $result->durationMs,
                $request->streamFile,
            );
        }

        return new AgentResult(
            answer: $parsed->answer,
            toolCalls: $parsed->toolCalls,
            usage: $parsed->usage,
            turns: $parsed->turns,
            durationMs: $result->durationMs,
            failed: $result->timedOut || $parsed->error !== null,
            // The process knows whether it was cut for going too long or for
            // going quiet; flattening both to "timeout" throws away the half
            // that says which one to fix.
            error: $result->timedOut ? $result->failureReason() : $parsed->error,
            streamFile: $request->streamFile,
            toolOutputs: $parsed->toolOutputs,
        );
    }

    /**
     * Yes: `CLAUDE.md` is collected from the working directory upwards to the
     * filesystem root, so anything this repository puts beside a target is
     * project instructions as far as the agent is concerned.
     */
    public function readsInstructionsAboveWorkspace(): bool
    {
        return true;
    }

    public function attachedMcpServers(string $workspace, Sandbox $sandbox, HarnessConfig $harness): array
    {
        $names = [];
        foreach ($this->mcpConfigFiles($workspace) as $file) {
            foreach (array_keys((array)(Json::readFile($workspace . '/' . $file)['mcpServers'] ?? [])) as $name) {
                $names[] = (string)$name;
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * The MCP configs this arm runs with, in the order Claude Code is given
     * them.
     *
     * @return list<string>
     */
    private function mcpConfigFiles(string $workspace): array
    {
        $files = [];
        foreach ([self::MCP_CONFIG, self::PROJECT_MCP_CONFIG] as $file) {
            if (is_file($workspace . '/' . $file)) {
                $files[] = $file;
            }
        }

        return $files;
    }

    /** @return array<string, mixed> */
    private function mcpEntry(McpServerConfig $server): array
    {
        if ($server->transport === McpServerConfig::TRANSPORT_HTTP) {
            return array_filter([
                'type' => 'http',
                'url' => $server->url,
                'headers' => $server->headers ?: null,
            ], static fn ($v): bool => $v !== null);
        }

        $command = $server->command;

        return array_filter([
            'type' => 'stdio',
            'command' => array_shift($command),
            'args' => $command,
            'env' => $server->env ?: null,
        ], static fn ($v): bool => $v !== null && $v !== []);
    }
}
