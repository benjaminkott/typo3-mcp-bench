<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Grading;

/** One assertion's outcome, kept individually so a failure says which one. */
final readonly class CheckResult
{
    public function __construct(
        public string $type,
        public bool $passed,
        public string $detail,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['type' => $this->type, 'passed' => $this->passed, 'detail' => $this->detail];
    }
}
