<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Provision;

use TYPO3\McpBench\Config\Arm;
use TYPO3\McpBench\Config\BenchConfig;
use TYPO3\McpBench\Harness\HarnessAdapter;
use TYPO3\McpBench\Harness\ProvisionPlan;
use TYPO3\McpBench\Sandbox\Sandbox;
use TYPO3\McpBench\Support\BenchException;
use TYPO3\McpBench\Support\Fs;
use TYPO3\McpBench\Target\Target;

/**
 * Puts a target workspace into the state one arm describes, and verifies it.
 *
 * Provisioning always runs immediately after {@see Target::reset()}, which
 * restores tracked files and removes untracked ones — so the previous arm's
 * configuration is already gone and this class never has to guess what to strip.
 * For a target that cannot reset, the adapter's declared artefact paths are
 * removed as a fallback.
 *
 * Two provisioning styles are supported and they measure different things. The
 * declarative one writes exactly the servers and skills bench.yaml names, which
 * isolates the tools. The installer one runs the package's real install command,
 * which measures what a user actually gets — including whatever defaults the
 * installer picks and any skills it ships alongside the server.
 */
final readonly class Provisioner
{
    public function __construct(
        private BenchConfig $config,
    ) {}

    public function plan(Arm $arm): ProvisionPlan
    {
        $provision = $arm->provision;

        return new ProvisionPlan(
            provisionName: $provision->name,
            mcpServers: array_map($this->config->mcpServer(...), $provision->mcp),
            skillSets: array_map($this->config->skillSet(...), $provision->skills),
            instructions: $provision->instructions,
            installer: $provision->installer,
        );
    }

    public function apply(Arm $arm, Target $target, HarnessAdapter $adapter, Sandbox $sandbox): ProvisionOutcome
    {
        $plan = $this->plan($arm);
        $workspace = $target->workspace();
        $problems = [];

        if ($plan->installer !== null) {
            $artefacts = $this->runInstaller($plan, $arm, $target);
        } else {
            $artefacts = $adapter->provision($plan, $arm->harness, $workspace);
        }

        $attached = $adapter->attachedMcpServers($workspace, $sandbox, $arm->harness);

        // The control arm is the measurement everything else is compared
        // against; an MCP server leaking into it would flatter every other arm.
        if ($arm->isControl() && $attached !== []) {
            $problems[] = sprintf('control arm has MCP server(s) attached: %s', implode(', ', $attached));
        }

        if ($plan->installer === null) {
            $missing = array_diff($plan->mcpServerNames(), $attached);
            if ($missing !== []) {
                $problems[] = sprintf('MCP server(s) not attached after provisioning: %s', implode(', ', $missing));
            }
        } elseif (!$arm->isControl() && $attached === [] && $plan->installer->artefacts === []) {
            $problems[] = 'the installer ran but attached no MCP server and declared no artefacts to verify';
        }

        foreach ($plan->installer !== null ? $plan->installer->artefacts : [] as $artefact) {
            if (!file_exists($workspace . '/' . ltrim($artefact, '/'))) {
                $problems[] = sprintf('installer artefact missing: %s', $artefact);
            }
        }

        foreach ($plan->skillSets as $skillSet) {
            if (!is_dir($skillSet->source)) {
                $problems[] = sprintf('skill set "%s" has no source directory at %s', $skillSet->name, $skillSet->source);
            }
        }

        return new ProvisionOutcome($artefacts, $attached, $problems);
    }

    /**
     * Removes the adapter's own artefacts. Only needed for targets without a
     * reset; git-backed targets have already been cleaned.
     */
    public function strip(HarnessAdapter $adapter, Target $target): void
    {
        foreach ($adapter->artefactPaths() as $path) {
            $full = $target->workspace() . '/' . ltrim($path, '/');
            if (file_exists($full)) {
                Fs::remove($full);
            }
        }
    }

    /** @return list<string> */
    private function runInstaller(ProvisionPlan $plan, Arm $arm, Target $target): array
    {
        $installer = $plan->installer;
        if ($installer === null) {
            return [];
        }

        // `${harness}` is the one placeholder left unresolved by the config
        // loader, because it is bound per arm rather than per file — it is what
        // makes `--agent=${harness}` work across the matrix.
        $command = array_map(
            static fn (string $part): string => str_replace('${harness}', $arm->harness->name, $part),
            $installer->command,
        );

        $shell = implode(' ', array_map(escapeshellarg(...), $command));
        $result = $installer->inTarget
            ? $target->exec($shell, $installer->env, 600)
            : $target->execHost($shell, $installer->env, 600);

        if (!$result->isSuccessful()) {
            throw new BenchException(sprintf(
                "the installer for provision \"%s\" failed:\n  %s\n%s",
                $plan->provisionName,
                $shell,
                trim(substr($result->stderr ?: $result->stdout, -1500)),
            ));
        }

        return $installer->artefacts;
    }
}
