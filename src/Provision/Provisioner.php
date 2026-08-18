<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Provision;

use TYPO3\McpBench\Config\Arm;
use TYPO3\McpBench\Config\BenchConfig;
use TYPO3\McpBench\Config\SubjectConfig;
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
 * Three provisioning styles, measuring different things.
 *
 * `subject:` is the normal one: the package is already in the workspace, because
 * the master this run was copied from had it installed, and all that is left is
 * to run its own install command with the arm's harness bound. What that command
 * produces is not declared anywhere — it is read back afterwards as the
 * difference between the workspace and the master. A package that starts
 * shipping a new skill, or stops shipping one, is measured correctly the next
 * time the target is built, with nothing to update by hand.
 *
 * `installer:` is the same idea for a package that is already in the target for
 * some other reason, and `mcp:`/`skills:` are declarative reconstructions kept
 * for dissection arms — the only case where saying exactly what to equip is the
 * point rather than a liability.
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
            subject: $provision->subject !== null ? $this->config->subject($provision->subject) : null,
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

        if ($plan->subject !== null) {
            // The harness baseline is written first, even though the installer
            // is about to write to the same file. It carries the policy that
            // has to hold for every arm equally — web search and fetch off —
            // and an arm that silently kept them because its provisioning took
            // a different code path would be measured against a control that
            // did not have them. The installer merges its server on top; if it
            // overwrites instead, `subject:inspect` shows opencode.json in the
            // footprint and the policy check below fails.
            $adapter->provision($plan, $arm->harness, $workspace);
            $artefacts = $this->runSubjectInstall($plan->subject, $arm, $target);
        } elseif ($plan->installer !== null) {
            $artefacts = $this->runInstaller($plan, $arm, $target);
        } else {
            $artefacts = $adapter->provision($plan, $arm->harness, $workspace);
        }

        // Read back before anything else looks at the workspace: this is the
        // only moment at which the difference is purely what provisioning did.
        $footprint = $target->changesSinceReset($arm->provision->subject);

        $attached = $adapter->attachedMcpServers($workspace, $sandbox, $arm->harness);

        // The control arm is the measurement everything else is compared
        // against; an MCP server leaking into it would flatter every other arm.
        if ($arm->isControl() && $attached !== []) {
            $problems[] = sprintf('control arm has MCP server(s) attached: %s', implode(', ', $attached));
        }

        if ($plan->subject !== null) {
            // The failure this catches is specific and expensive. Several TYPO3
            // MCP packages write `.mcp.json`, which is Claude Code's format;
            // opencode reads `opencode.json` and would never load the server.
            // The arm would run, answer, and be scored as "the tool did not
            // help" when the tool was never connected. Void says so instead.
            if ($attached === []) {
                $problems[] = sprintf(
                    'subject "%s" installed but attached no MCP server under harness "%s"'
                    . ' — its installer may write a configuration format this harness does not read',
                    $plan->subject->name,
                    $arm->harness->name,
                );
            }
            if ($footprint === []) {
                $problems[] = sprintf('subject "%s" installed but changed nothing in the workspace', $plan->subject->name);
            }
        } elseif ($plan->installer === null) {
            $missing = array_diff($plan->mcpServerNames(), $attached);
            if ($missing !== []) {
                $problems[] = sprintf('MCP server(s) not attached after provisioning: %s', implode(', ', $missing));
            }
        } elseif (!$arm->isControl() && $attached === [] && $plan->installer->artefacts === []) {
            $problems[] = 'the installer ran but attached no MCP server and declared no artefacts to verify';
        }

        // Optional, and rarely worth writing: the footprint already reports
        // what appeared. An explicit artefact is for the one file whose absence
        // would otherwise pass unnoticed.
        $declared = [];
        if ($plan->subject !== null) {
            $declared = $plan->subject->artefacts;
        } elseif ($plan->installer !== null) {
            $declared = $plan->installer->artefacts;
        }

        foreach ($declared as $artefact) {
            if (!file_exists($workspace . '/' . ltrim($artefact, '/'))) {
                $problems[] = sprintf('declared artefact missing after provisioning: %s', $artefact);
            }
        }

        foreach ($plan->skillSets as $skillSet) {
            if (!is_dir($skillSet->source)) {
                $problems[] = sprintf('skill set "%s" has no source directory at %s', $skillSet->name, $skillSet->source);
            }
        }

        return new ProvisionOutcome($artefacts, $attached, $problems, $footprint);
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

    /**
     * Runs the subject's own install command.
     *
     * Composer already put the package there when the master was built, so this
     * is only the part that depends on the arm: `${harness}` is bound here
     * because it is the one placeholder the config loader cannot resolve, being
     * per arm rather than per file.
     *
     * @return list<string>
     */
    private function runSubjectInstall(SubjectConfig $subject, Arm $arm, Target $target): array
    {
        if ($subject->install === []) {
            return $subject->artefacts;
        }

        $command = array_map(
            static fn (string $part): string => str_replace('${harness}', $arm->harness->name, $part),
            $subject->install,
        );
        $shell = implode(' ', array_map(escapeshellarg(...), $command));
        $result = $target->exec($shell, $subject->installEnv, 600);

        if (!$result->isSuccessful()) {
            throw new BenchException(sprintf(
                "the install command for subject \"%s\" failed:\n  %s\n%s",
                $subject->name,
                $shell,
                trim(substr($result->stderr ?: $result->stdout, -1500)),
            ));
        }

        return $subject->artefacts;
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
