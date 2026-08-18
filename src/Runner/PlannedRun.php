<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Runner;

use TYPO3\McpBench\Cases\BenchCase;
use TYPO3\McpBench\Config\Arm;

/** One case, under one arm, on one repetition. */
final readonly class PlannedRun
{
    public function __construct(
        public Arm $arm,
        public BenchCase $case,
        public int $rep,
    ) {}

    public function describe(): string
    {
        return sprintf('%s  %s  rep %d', $this->case->id, $this->arm->id(), $this->rep);
    }
}
