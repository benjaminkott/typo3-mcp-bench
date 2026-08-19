<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Runner;

use TYPO3\McpBench\Cases\BenchCase;
use TYPO3\McpBench\Config\Arm;

/**
 * Exactly what a sweep will do, decided before anything is spent.
 *
 * Built up front so `--dry-run` can print the real plan rather than a
 * description of one, and so the run count — and with it the rough cost — is
 * known before the first model call.
 */
final readonly class SweepPlan
{
    /**
     * @param list<Arm>       $arms
     * @param list<BenchCase> $cases
     */
    public function __construct(
        public array $arms,
        public array $cases,
        public int $reps,
        public string $label = '',
        public int $targetConcurrency = 1,
        /**
         * The suite these cases came from.
         *
         * Recorded even when `--case` narrowed the selection, together with the
         * flag saying so: a hand-picked subset is not the suite, and a row that
         * claimed to be one would pool against tables it never answered in full.
         */
        public string $suite = 'full',
        public bool $partial = false,
    ) {}

    /** @return list<PlannedRun> */
    public function runs(): array
    {
        $runs = [];
        foreach ($this->arms as $arm) {
            foreach ($this->cases as $case) {
                if (!$case->appliesTo($arm->target->name)) {
                    continue;
                }
                for ($rep = 1; $rep <= $this->reps; ++$rep) {
                    $runs[] = new PlannedRun($arm, $case, $rep);
                }
            }
        }

        return $runs;
    }

    /**
     * Runs grouped by target. Within a group order is fixed and serial —
     * resetting a target's state makes concurrency inside it impossible — while
     * the groups themselves are independent.
     *
     * @return array<string, list<PlannedRun>>
     */
    public function runsByTarget(): array
    {
        $groups = [];
        foreach ($this->runs() as $run) {
            $groups[$run->arm->target->name][] = $run;
        }

        return $groups;
    }

    public function totalRuns(): int
    {
        return \count($this->runs());
    }
}
