<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Grading;

/**
 * Whether one answer was right, and — separately — whether it was confidently
 * wrong.
 *
 * Success and hallucination are deliberately independent. An answer can satisfy
 * every assertion and still repeat the trap the case author wrote down in
 * advance, and that combination is worth seeing: it is how a tool that returns
 * the right value alongside a plausible falsehood gets caught.
 *
 * `passed` is nullable because a case awaiting a judge has no verdict yet, and
 * recording that as a failure would understate every arm equally but silently.
 */
final readonly class Verdict
{
    /** @param list<CheckResult> $checks */
    public function __construct(
        public ?bool $passed,
        public array $checks = [],
        public bool $hallucinated = false,
        public ?string $reason = null,
        public bool $judgePending = false,
        public ?float $judgeScore = null,
    ) {}

    public static function pending(): self
    {
        return new self(null, [], false, 'awaiting judge', judgePending: true);
    }

    public function withJudge(bool $passed, float $score, string $reason): self
    {
        return new self(
            passed: $this->failedDeterministically() ? false : $passed,
            checks: [...$this->checks, new CheckResult('judge', $passed, $reason)],
            hallucinated: $this->hallucinated,
            reason: $reason,
            judgePending: false,
            judgeScore: $score,
        );
    }

    public function failedDeterministically(): bool
    {
        foreach ($this->checks as $check) {
            if (!$check->passed && $check->type !== 'judge') {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'passed' => $this->passed,
            'hallucinated' => $this->hallucinated,
            'judge_pending' => $this->judgePending,
            'judge_score' => $this->judgeScore,
            'reason' => $this->reason,
            'checks' => array_map(static fn (CheckResult $c): array => $c->toArray(), $this->checks),
        ];
    }
}
