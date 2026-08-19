<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Grading;

/**
 * One assertion's outcome, kept individually so a failure says which one.
 *
 * The detail is a record, not terminal output. A check script that colours its
 * own error message writes escape sequences into the ledger, where they are
 * read back by a browser and by whoever opens the JSON — so they are stripped
 * on the way in rather than left for every reader to cope with.
 */
final readonly class CheckResult
{
    public string $detail;

    public function __construct(
        public string $type,
        public bool $passed,
        string $detail,
    ) {
        $this->detail = (string)preg_replace('/\e\[[0-9;]*[A-Za-z]/', '', $detail);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['type' => $this->type, 'passed' => $this->passed, 'detail' => $this->detail];
    }
}
