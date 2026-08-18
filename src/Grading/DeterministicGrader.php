<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Grading;

use TYPO3\McpBench\Cases\BenchCase;
use TYPO3\McpBench\Support\Fs;
use TYPO3\McpBench\Target\Target;

/**
 * Grades what can be graded without a model.
 *
 * Assertions run against the answer text; the script check runs against the
 * live installation, which is the only way to grade a code change honestly —
 * "I added the field" is worth nothing if TYPO3 never picked it up, and a model
 * that says it did is exactly the failure mode worth catching.
 *
 * The script receives `$RESPONSE_FILE` and `$ORACLE_FILE` and is judged by its
 * exit code, so a case author writes ordinary shell rather than learning an
 * assertion DSL.
 */
final readonly class DeterministicGrader
{
    public function grade(BenchCase $case, string $answer, string $responseFile, ?string $oracleFile, Target $target): Verdict
    {
        $checks = [];
        $expect = $case->expect;

        foreach ($expect->contains as $needle) {
            $checks[] = new CheckResult(
                'contains',
                stripos($answer, $needle) !== false,
                $needle,
            );
        }

        foreach ($expect->matches as $pattern) {
            $checks[] = new CheckResult(
                'matches',
                @preg_match($pattern, $answer) === 1,
                $pattern,
            );
        }

        foreach ($expect->notContains as $needle) {
            $checks[] = new CheckResult(
                'not_contains',
                stripos($answer, $needle) === false,
                $needle,
            );
        }

        foreach ($expect->anyOf as $index => $group) {
            $hit = false;
            foreach ($group as $needle) {
                if (stripos($answer, $needle) !== false) {
                    $hit = true;
                    break;
                }
            }
            $checks[] = new CheckResult('any_of', $hit, sprintf('[%d] %s', $index, implode(' | ', $group)));
        }

        if ($expect->script !== null) {
            $result = $target->execHost(
                $expect->script->shell,
                [
                    'RESPONSE_FILE' => $responseFile,
                    'ORACLE_FILE' => $oracleFile ?? '',
                ],
                $expect->script->timeoutSeconds,
            );
            $checks[] = new CheckResult(
                'script',
                $result->isSuccessful(),
                $result->isSuccessful() ? 'exit 0' : ($result->failureReason() ?? 'failed'),
            );
        }

        $hallucinated = $case->trap?->isTriggeredBy($answer) ?? false;

        // Nothing deterministic to check: the judge owns the verdict.
        if ($checks === []) {
            return new Verdict(null, [], $hallucinated, 'awaiting judge', judgePending: $case->needsJudge());
        }

        $failed = array_filter($checks, static fn (CheckResult $c): bool => !$c->passed);
        $deterministicPass = $failed === [];

        if ($case->needsJudge()) {
            return new Verdict(
                passed: $deterministicPass ? null : false,
                checks: $checks,
                hallucinated: $hallucinated,
                reason: $deterministicPass ? 'awaiting judge' : $this->summarise($failed),
                judgePending: $deterministicPass,
            );
        }

        return new Verdict(
            passed: $deterministicPass,
            checks: $checks,
            hallucinated: $hallucinated,
            reason: $deterministicPass ? null : $this->summarise($failed),
        );
    }

    /** Ground truth for the case, produced by the target itself, never by the tools under test. */
    public function generateOracle(BenchCase $case, Target $target, string $oracleFile): ?string
    {
        if ($case->oracle === null) {
            return null;
        }
        $result = $target->execHost($case->oracle->shell, timeoutSeconds: $case->oracle->timeoutSeconds);
        Fs::write($oracleFile, $result->stdout);

        return $result->stdout;
    }

    /** @param array<int, CheckResult> $failed */
    private function summarise(array $failed): string
    {
        $parts = array_map(
            static fn (CheckResult $c): string => sprintf('%s(%s)', $c->type, $c->detail),
            array_slice(array_values($failed), 0, 3),
        );

        return 'failed: ' . implode(', ', $parts) . (\count($failed) > 3 ? sprintf(' +%d more', \count($failed) - 3) : '');
    }
}
