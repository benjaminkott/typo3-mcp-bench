<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Grading;

use TYPO3\McpBench\Cases\BenchCase;
use TYPO3\McpBench\Config\Arm;
use TYPO3\McpBench\Config\BenchConfig;
use TYPO3\McpBench\Config\ProvisionConfig;
use TYPO3\McpBench\Config\TargetConfig;
use TYPO3\McpBench\Harness\AdapterRegistry;
use TYPO3\McpBench\Harness\AgentRequest;
use TYPO3\McpBench\Harness\ProvisionPlan;
use TYPO3\McpBench\Sandbox\Sandbox;
use TYPO3\McpBench\Storage\RunHandle;
use TYPO3\McpBench\Support\BenchException;
use TYPO3\McpBench\Support\Fs;
use TYPO3\McpBench\Support\Paths;

/**
 * Grades the answers no checker can reach.
 *
 * Two rules keep it from quietly corrupting the result. The judge runs from an
 * empty workspace with an explicitly empty provision, so it never has the tools
 * under test — grading with them would make the benchmark its own oracle. And a
 * judge verdict can only ever *fail* a run that already passed its deterministic
 * checks; it cannot rescue one that failed them, so a lenient judge model can
 * soften the ranking but never invent a success.
 *
 * The verdict is requested as JSON and extracted with a balanced-brace scan,
 * because models wrap JSON in prose and code fences no matter how firmly they
 * are asked not to.
 */
final readonly class JudgeRunner
{
    public function __construct(
        private BenchConfig $config,
        private Paths $paths,
        private AdapterRegistry $adapters,
    ) {}

    /**
     * @param list<BenchCase>        $cases
     * @param \Closure(string): void $log
     *
     * @return int the number of rows judged
     */
    public function judge(RunHandle $run, array $cases, \Closure $log, bool $force = false): int
    {
        if (!$this->config->judge->enabled) {
            $log('judging is disabled in bench.yaml');

            return 0;
        }

        $byId = [];
        foreach ($cases as $case) {
            $byId[$case->id] = $case;
        }

        $arm = $this->judgeArm();
        $adapter = $this->adapters->get($arm->harness->adapter);
        $workspace = $this->paths->var('judge', $run->id);
        Fs::ensureDirectory($workspace);
        $adapter->provision(new ProvisionPlan('judge'), $arm->harness, $workspace);

        $rows = $run->rows();
        $judged = 0;

        foreach ($rows as $index => $row) {
            if (($row['judge_pending'] ?? false) !== true && !$force) {
                continue;
            }
            $case = $byId[(string)($row['case'] ?? '')] ?? null;
            if ($case === null || $case->expect->judgeRubric === null) {
                continue;
            }

            $answer = $this->answerFor($run, $row);
            if (trim($answer) === '') {
                $rows[$index] = $this->applyVerdict($row, false, 0.0, 'empty answer');
                ++$judged;
                continue;
            }

            $sandbox = Sandbox::create($this->paths, $run->id, 'judge', $arm->harness->sandbox);
            $streamFile = $this->paths->var('streams', $run->id, sprintf('judge__%s__%s__rep-%s.jsonl', $case->id, Fs::slug((string)$row['arm']), (string)$row['rep']));

            $result = $adapter->invoke(
                new AgentRequest(
                    arm: $arm,
                    prompt: $this->prompt($case, $answer, $this->oracleFor($run, $case)),
                    workspace: $workspace,
                    sandbox: $sandbox,
                    timeoutSeconds: $this->config->judge->timeoutSeconds,
                    streamFile: $streamFile,
                    stderrFile: $streamFile . '.stderr',
                ),
                $arm->harness,
            );

            $verdict = $this->extractVerdict($result->answer);
            if ($verdict === null) {
                $log(sprintf('  !! %s / %s rep %s: judge returned no usable JSON', $case->id, (string)$row['arm'], (string)$row['rep']));
                continue;
            }

            $rows[$index] = $this->applyVerdict($row, $verdict['passed'], $verdict['score'], $verdict['reason']);
            ++$judged;
            $log(sprintf(
                '  %-28s %-34s rep %s  %s  %s',
                $case->id,
                (string)$row['arm'],
                (string)$row['rep'],
                $verdict['passed'] ? 'pass' : 'FAIL',
                mb_substr($verdict['reason'], 0, 60),
            ));
        }

        $run->rewrite($rows);

        return $judged;
    }

    private function judgeArm(): Arm
    {
        $judge = $this->config->judge;
        $modelName = $judge->model ?? array_key_first($this->config->models);
        if ($modelName === null) {
            throw new BenchException('no model configured for the judge — set judge.model in bench.yaml');
        }
        $model = $this->config->model($modelName);
        $harnessName = $judge->harness ?? $model->harnesses[0] ?? array_key_first($this->config->harnesses);
        if ($harnessName === null) {
            throw new BenchException('no harness configured for the judge — set judge.harness in bench.yaml');
        }

        return new Arm(
            harness: $this->config->harness($harnessName),
            model: $model,
            provision: new ProvisionConfig('judge'),
            target: new TargetConfig('judge', 'directory'),
        );
    }

    private function prompt(BenchCase $case, string $answer, string $oracle): string
    {
        return <<<PROMPT
            You are grading one answer from a benchmark of TYPO3 development assistants.
            Grade only what is in front of you. Do not use any tools, do not read files,
            and do not look anything up — if the ground truth below does not settle it,
            say so in the reason and fail the answer.

            === QUESTION PUT TO THE ASSISTANT ===
            {$case->prompt}

            === GROUND TRUTH (produced by the system under test, not by an assistant) ===
            {$oracle}

            === RUBRIC ===
            {$case->expect->judgeRubric}

            === THE ANSWER TO GRADE ===
            {$answer}

            Reply with a single JSON object and nothing else:
            {"passed": true|false, "score": 0.0-1.0, "reason": "one sentence"}
            PROMPT;
    }

    /** @return array{passed: bool, score: float, reason: string}|null */
    private function extractVerdict(string $text): ?array
    {
        $json = $this->firstJsonObject($text);
        if ($json === null) {
            return null;
        }
        $decoded = json_decode($json, true);
        if (!\is_array($decoded) || !\array_key_exists('passed', $decoded)) {
            return null;
        }

        return [
            'passed' => (bool)$decoded['passed'],
            'score' => (float)($decoded['score'] ?? ((bool)$decoded['passed'] ? 1.0 : 0.0)),
            'reason' => (string)($decoded['reason'] ?? ''),
        ];
    }

    /** Balanced-brace scan: survives code fences, prose wrappers and trailing chatter. */
    private function firstJsonObject(string $text): ?string
    {
        $depth = 0;
        $start = null;
        $inString = false;
        $escaped = false;

        for ($i = 0, $length = \strlen($text); $i < $length; ++$i) {
            $char = $text[$i];
            if ($inString) {
                if ($escaped) {
                    $escaped = false;
                } elseif ($char === '\\') {
                    $escaped = true;
                } elseif ($char === '"') {
                    $inString = false;
                }
                continue;
            }
            if ($char === '"') {
                $inString = true;
                continue;
            }
            if ($char === '{') {
                if ($depth === 0) {
                    $start = $i;
                }
                ++$depth;
                continue;
            }
            if ($char === '}' && $depth > 0) {
                --$depth;
                if ($depth === 0 && $start !== null) {
                    return substr($text, $start, $i - $start + 1);
                }
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function applyVerdict(array $row, bool $passed, float $score, string $reason): array
    {
        $deterministicFailure = false;
        foreach ((array)($row['checks'] ?? []) as $check) {
            if (\is_array($check) && ($check['passed'] ?? true) === false && ($check['type'] ?? '') !== 'judge') {
                $deterministicFailure = true;
            }
        }

        $checks = (array)($row['checks'] ?? []);
        $checks[] = ['type' => 'judge', 'passed' => $passed, 'detail' => $reason];

        $row['passed'] = $deterministicFailure ? false : $passed;
        $row['judge_pending'] = false;
        $row['judge_score'] = $score;
        $row['verdict_reason'] = $reason;
        $row['checks'] = $checks;

        return $row;
    }

    /** @param array<string, mixed> $row */
    private function answerFor(RunHandle $run, array $row): string
    {
        $file = $run->directory . '/responses/' . (string)($row['response_file'] ?? '');

        return is_file($file) ? Fs::read($file) : '';
    }

    private function oracleFor(RunHandle $run, BenchCase $case): string
    {
        $file = $run->directory . '/oracles/' . $case->id . '.txt';

        return is_file($file) ? trim(Fs::read($file)) : '(no oracle recorded for this case)';
    }
}
