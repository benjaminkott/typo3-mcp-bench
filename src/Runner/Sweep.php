<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Runner;

use TYPO3\McpBench\Cases\BenchCase;
use TYPO3\McpBench\Cases\CaseContext;
use TYPO3\McpBench\Config\Arm;
use TYPO3\McpBench\Config\BenchConfig;
use TYPO3\McpBench\Config\SubjectVersions;
use TYPO3\McpBench\Grading\DeterministicGrader;
use TYPO3\McpBench\Grading\Verdict;
use TYPO3\McpBench\Harness\AdapterRegistry;
use TYPO3\McpBench\Harness\AgentRequest;
use TYPO3\McpBench\Harness\AgentResult;
use TYPO3\McpBench\Provision\ProvisionOutcome;
use TYPO3\McpBench\Provision\Provisioner;
use TYPO3\McpBench\Sandbox\Sandbox;
use TYPO3\McpBench\Storage\RunHandle;
use TYPO3\McpBench\Storage\RunRecord;
use TYPO3\McpBench\Support\BenchException;
use TYPO3\McpBench\Support\Fs;
use TYPO3\McpBench\Support\Json;
use TYPO3\McpBench\Support\Paths;
use TYPO3\McpBench\Target\Target;
use TYPO3\McpBench\Target\TargetFactory;

/**
 * Executes a plan and writes the ledger.
 *
 * The order of operations inside one run is the load-bearing part, and each
 * step exists because skipping it produces a plausible wrong number:
 *
 *   reset → provision → verify → seed → oracle → invoke → grade → record
 *
 * Reset first, so the arm's configuration cannot be inherited from the previous
 * run. Verify before spending anything, so an arm whose install silently failed
 * is refused rather than measured as a null result. Seed the case's breakage
 * after reset, so every arm faces the identical fault. Take ground truth from
 * the target itself, never from the tools under test, or the benchmark becomes
 * its own oracle.
 */
final class Sweep
{
    /** @var array<string, Target> */
    private array $targets = [];

    /** @var array<string, CaseContext> */
    private array $contexts = [];

    public function __construct(
        private readonly BenchConfig $config,
        private readonly SubjectVersions $subjectVersions,
        private readonly Paths $paths,
        private readonly AdapterRegistry $adapters,
        private readonly TargetFactory $targetFactory,
        private readonly Provisioner $provisioner,
        private readonly DeterministicGrader $grader = new DeterministicGrader(),
    ) {}

    /**
     * Everything that would make the sweep meaningless, checked before the
     * first model call.
     *
     * @param list<Arm> $arms
     *
     * @return list<string> problems; empty means good to go
     */
    public function preflight(array $arms): array
    {
        $problems = [];
        $seenHarness = [];
        $seenTarget = [];

        foreach ($arms as $arm) {
            $harnessName = $arm->harness->name;
            if (!isset($seenHarness[$harnessName])) {
                $seenHarness[$harnessName] = true;
                if (!$this->adapters->has($arm->harness->adapter)) {
                    $problems[] = sprintf(
                        'harness "%s" uses adapter "%s", which does not exist (available: %s)',
                        $harnessName,
                        $arm->harness->adapter,
                        implode(', ', $this->adapters->names()),
                    );
                    continue;
                }
                $reason = $this->adapters->get($arm->harness->adapter)->unavailableReason($arm->harness);
                if ($reason !== null) {
                    $problems[] = sprintf('harness "%s": %s', $harnessName, $reason);
                }
            }

            $targetName = $arm->target->name;
            if (!isset($seenTarget[$targetName])) {
                $seenTarget[$targetName] = true;
                $target = $this->target($arm);
                $reason = $target->unavailableReason();
                if ($reason !== null) {
                    $problems[] = sprintf('target "%s": %s', $targetName, $reason);
                }
                $reachable = $this->adapters->has($arm->harness->adapter)
                    && $this->adapters->get($arm->harness->adapter)->readsInstructionsAboveWorkspace();
                foreach ($reachable ? $this->strayInstructionFiles($target->workspace()) : [] as $file) {
                    $problems[] = sprintf(
                        "target \"%s\" runs below %s, and harness \"%s\" reads instruction files from\n"
                        . "  parent directories. Whatever that file says reaches the agent as project\n"
                        . "  instructions, and this repository's conventions describe the experiment.\n"
                        . '  Move the target out of the repository, or run this case under a harness'
                        . ' that stops at the project root.',
                        $targetName,
                        $file,
                        $arm->harness->name,
                    );
                }
            }

            foreach ($arm->provision->skills as $skillSetName) {
                $skillSet = $this->config->skillSet($skillSetName);
                if (!is_dir($skillSet->source)) {
                    // The first thing a fresh checkout hits, because the path
                    // points at a sibling repository that is not there yet.
                    // Naming the fix is worth more than naming the problem.
                    $problems[] = sprintf(
                        'skill set "%s" (used by provision "%s") has no source directory at %s'
                        . ' — point it at your checkout in bench.local.yaml, e.g.'
                        . ' `vars: {DEV_COMPANION_REPO: /path/to/checkout}`',
                        $skillSetName,
                        $arm->provision->name,
                        $skillSet->source,
                    );
                }
            }
        }

        return array_values(array_unique($problems));
    }

    /**
     * @param \Closure(string): void          $log
     * @param \Closure(RunRecord): void|null  $onRecord
     */
    public function execute(SweepPlan $plan, RunHandle $run, \Closure $log, ?\Closure $onRecord = null): void
    {
        $groups = $plan->runsByTarget();

        // Serial within a target, because reset restores shared state; parallel
        // across targets, because they share nothing. Forking is used only when
        // it actually buys something.
        if (\count($groups) > 1 && $plan->targetConcurrency > 1 && \function_exists('pcntl_fork')) {
            $this->executeForked($groups, $run, $plan, $log);

            return;
        }

        foreach ($groups as $targetName => $runs) {
            $log(sprintf('target %s — %d runs', $targetName, \count($runs)));
            $this->executeGroup($runs, $run, $plan, $log, $onRecord);
        }
    }

    /**
     * @param array<string, list<PlannedRun>> $groups
     */
    private function executeForked(array $groups, RunHandle $run, SweepPlan $plan, \Closure $log): void
    {
        $children = [];
        $slots = max(1, $plan->targetConcurrency);

        foreach ($groups as $targetName => $runs) {
            while (\count($children) >= $slots) {
                $pid = pcntl_wait($status);
                unset($children[$pid]);
            }
            $pid = pcntl_fork();
            if ($pid === -1) {
                throw new BenchException('could not fork a worker for target ' . $targetName);
            }
            if ($pid === 0) {
                // Child: one target, start to finish. Ledger appends are
                // O_APPEND with an exclusive lock, so rows never interleave.
                $this->targets = [];
                $this->executeGroup($runs, $run, $plan, $log, null);
                exit(0);
            }
            $children[$pid] = $targetName;
        }

        while ($children !== []) {
            $pid = pcntl_wait($status);
            if ($pid > 0) {
                unset($children[$pid]);
            }
        }
    }

    /**
     * @param list<PlannedRun>               $runs
     * @param \Closure(string): void         $log
     * @param \Closure(RunRecord): void|null $onRecord
     */
    private function executeGroup(array $runs, RunHandle $run, SweepPlan $plan, \Closure $log, ?\Closure $onRecord): void
    {
        /** @var array<string, string> $oracleCache case id => oracle file */
        $oracleCache = [];

        foreach ($runs as $planned) {
            $record = $this->executeOne($planned, $run, $log, $oracleCache);
            $run->append($record);
            $onRecord?->__invoke($record);
        }
    }

    /** @param array<string, string> $oracleCache */
    private function executeOne(PlannedRun $planned, RunHandle $run, \Closure $log, array &$oracleCache): RunRecord
    {
        $arm = $planned->arm;
        $target = $this->target($arm);
        // Bound per target, so one case can address several of them without
        // hard-coding a hostname or a path into its prompt.
        $case = $this->context($target)->bind($planned->case);
        $adapter = $this->adapters->get($arm->harness->adapter);
        $startedAt = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format(\DateTimeInterface::ATOM);

        $target->reset($arm->provision->subject);

        $sandbox = Sandbox::create($this->paths, $run->id, $arm->id(), $arm->harness->sandbox);
        $provision = $this->provisioner->apply($arm, $target, $adapter, $sandbox);

        $responseFile = $run->responseFile($case->id, $arm->id(), $planned->rep);
        $streamFile = $run->streamFile($case->id, $arm->id(), $planned->rep);

        if (!$provision->isValid()) {
            // Spending a model call on a mis-provisioned arm would produce a
            // number that looks like a finding and is not one.
            Fs::write($responseFile, '');

            return new RunRecord(
                runId: $run->id,
                startedAt: $startedAt,
                case: $case,
                arm: $arm,
                rep: $planned->rep,
                result: AgentResult::failure('provisioning failed: ' . implode('; ', $provision->problems)),
                verdict: new Verdict(null, [], false, 'not run'),
                provision: $provision,
                toolCalls: [],
                responseFile: $responseFile,
                streamFile: null,
                void: true,
                voidReason: 'provision-invalid',
                subjectVersion: $this->subjectVersion($arm),
            );
        }

        if ($case->precondition !== null) {
            $setup = $target->execHost($case->precondition->shell, timeoutSeconds: $case->precondition->timeoutSeconds);
            if (!$setup->isSuccessful()) {
                $log(sprintf('  !! %s: setup failed — %s', $case->id, $setup->failureReason() ?? 'unknown'));
            }
        }

        $oracleFile = $oracleCache[$case->id] ?? null;
        if ($oracleFile === null && $case->oracle !== null) {
            $oracleFile = $run->directory . '/oracles/' . $case->id . '.txt';
            $this->grader->generateOracle($case, $target, $oracleFile);
            $oracleCache[$case->id] = $oracleFile;
        }

        // The workspace as the agent will find it: provisioning and the case's
        // own setup have run, nothing else has. Taken now so the difference
        // measured afterwards is the agent's work alone rather than the
        // harness configuration and the fixture seeding that preceded it.
        $before = $target->changesSinceReset($arm->provision->subject);
        $target->markState();

        // Retries are for infrastructure only: a hung or crashed invocation is
        // noise from the provider, and one retry recovers a data point that
        // would otherwise be lost. A wrong answer is never retried — that would
        // be sampling until the result is flattering.
        $attempts = max(1, $this->config->run->retries + 1);
        for ($attempt = 1; $attempt <= $attempts; ++$attempt) {
            $result = $adapter->invoke(
                new AgentRequest(
                    arm: $arm,
                    prompt: $case->prompt,
                    workspace: $target->workspace(),
                    sandbox: $sandbox,
                    timeoutSeconds: $case->timeoutSeconds ?? $this->config->run->timeoutSeconds,
                    streamFile: $streamFile,
                    stderrFile: $streamFile . '.stderr',
                    maxUsd: $this->config->run->maxUsdPerRun,
                    attachedServers: $provision->attachedServers,
                    idleTimeoutSeconds: $this->config->run->idleTimeoutSeconds,
                ),
                $arm->harness,
            );

            if (!$result->failed || $attempt === $attempts) {
                break;
            }

            $log(sprintf(
                '  .. %s %s rep %d: %s — retrying (%d of %d)',
                $case->id,
                $arm->id(),
                $planned->rep,
                $result->error ?? 'invocation failed',
                $attempt,
                $attempts - 1,
            ));
            $target->reset($arm->provision->subject);
            $this->provisioner->apply($arm, $target, $adapter, $sandbox);
        }

        Fs::write($responseFile, $result->answer);

        // Before grading: a check may write a scratch file into the workspace,
        // and that is the benchmark's doing rather than the agent's.
        $changed = array_values(array_diff($target->changesSinceReset($arm->provision->subject), $before));
        $diff = $target->diffSinceMark();
        $diffFile = null;
        if ($diff !== null) {
            $diffFile = $run->directory . '/diffs/' . basename($responseFile, '.txt') . '.diff';
            Fs::write($diffFile, $diff);
        }

        // Beside the answer and the patch, and for the same reason: a row says
        // that a call returned 8k of something, and only the something says
        // whether the tool answered the question or buried it. Its own file
        // because it is read once, by someone asking why one run went the way
        // it did, and a ledger loaded in its hundreds must not carry it.
        $callsFile = null;
        if ($result->toolOutputs !== []) {
            $callsFile = $run->directory . '/calls/' . basename($responseFile, '.txt') . '.jsonl';
            Fs::write($callsFile, implode('', array_map(
                static fn ($output): string => Json::encode($output->toArray()) . "\n",
                $result->toolOutputs,
            )));
        }

        [$void, $voidReason] = $this->hygiene($arm, $result);

        // An invocation that never finished is not a wrong answer: we do not
        // know what the agent would have said. Recording it as a failure would
        // understate the arm and quietly move the number it was meant to
        // establish, so it is voided and reported separately.
        if (!$void && $result->failed) {
            $void = true;
            $voidReason = 'invocation-failed: ' . ($result->error ?? 'unknown');
        }

        $verdict = $void
            ? new Verdict(null, [], false, $voidReason)
            : $this->grader->grade($case, $result->answer, $responseFile, $oracleFile, $target);

        // Skills are named rather than counted, and only when one fired. A
        // package ships them by the dozen and they are loaded almost never, so
        // a column of zeroes would cost every line its width to say nothing —
        // while the run that did load one is the run worth finding in a log.
        $skills = $result->skillsUsed();
        $log(sprintf(
            '  %-28s %-34s rep %d  $%-8.4f %2d turns  mcp %-3d %s%s%s',
            $case->id,
            $arm->id(),
            $planned->rep,
            $result->usage->costUsd,
            $result->turns,
            \count($result->mcpCalls()),
            $this->verdictSymbol($verdict, $void),
            $verdict->hallucinated ? '  TRAP' : '',
            $skills === [] ? '' : '  skills: ' . implode(', ', $skills),
        ));

        return new RunRecord(
            workspaceChanges: $changed,
            diffFile: $diffFile,
            callsFile: $callsFile,
            sandboxDirectory: $sandbox->directory,
            subjectVersion: $this->subjectVersion($arm),
            runId: $run->id,
            startedAt: $startedAt,
            case: $case,
            arm: $arm,
            rep: $planned->rep,
            result: $result,
            verdict: $verdict,
            provision: $provision,
            toolCalls: $result->toolCalls,
            responseFile: $responseFile,
            streamFile: $result->streamFile,
            void: $void,
            voidReason: $voidReason,
        );
    }

    /**
     * Agent instruction files in a target's ancestry.
     *
     * Agent CLIs look for `AGENTS.md` and `CLAUDE.md` in the working directory
     * *and every directory above it*, so a file at this repository's root is
     * handed to the agent under test as if someone had written it for the
     * project. This repository's own conventions describe the benchmark in
     * plain words — including that the fixture is a fiction — which is exactly
     * what the whole concealment rule exists to keep away from an agent.
     *
     * Anything inside the workspace itself is fine and often correct: a real
     * project has an AGENTS.md, and a subject's installer writes one.
     *
     * @return list<string>
     */
    private function strayInstructionFiles(string $workspace): array
    {
        $found = [];
        $directory = \dirname(realpath($workspace) ?: $workspace);
        while (true) {
            foreach (['AGENTS.md', 'CLAUDE.md', 'GEMINI.md', '.cursorrules'] as $name) {
                if (is_file($directory . '/' . $name)) {
                    $found[] = $directory . '/' . $name;
                }
            }
            $parent = \dirname($directory);
            if ($parent === $directory) {
                return $found;
            }
            $directory = $parent;
        }
    }

    /** Which revision of the tool this arm measured, or null for the control. */
    private function subjectVersion(Arm $arm): ?string
    {
        $name = $arm->provision->subject;

        return $name === null
            ? null
            : $this->subjectVersions->of($this->config->subject($name), $arm->target->name);
    }

    /**
     * The one assertion that voids a run rather than skewing the aggregate: a
     * control arm that reached an MCP server was not a control arm.
     *
     * @return array{bool, string|null}
     */
    private function hygiene(Arm $arm, AgentResult $result): array
    {
        if ($arm->isControl() && $result->mcpCalls() !== []) {
            $names = implode(', ', array_map(static fn ($c): string => $c->name, $result->mcpCalls()));

            return [true, 'control-arm-used-mcp: ' . $names];
        }

        return [false, null];
    }

    private function verdictSymbol(Verdict $verdict, bool $void): string
    {
        if ($void) {
            return 'VOID';
        }

        return match ($verdict->passed) {
            true => 'pass',
            false => 'FAIL',
            null => $verdict->judgePending ? 'judge?' : '—',
        };
    }

    private function target(Arm $arm): Target
    {
        return $this->targets[$arm->target->name] ??= $this->targetFactory->create(
            $arm->target,
            $this->config->provisionedSubjects(),
        );
    }

    /** Describing a target can shell out, so it is done once per sweep. */
    private function context(Target $target): CaseContext
    {
        return $this->contexts[$target->name()] ??= CaseContext::fromTarget($target);
    }
}
