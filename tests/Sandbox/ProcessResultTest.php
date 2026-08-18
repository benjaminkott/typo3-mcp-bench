<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Tests\Sandbox;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TYPO3\McpBench\Sandbox\ProcessResult;

final class ProcessResultTest extends TestCase
{
    #[Test]
    public function a_stalled_run_is_distinguished_from_one_that_ran_too_long(): void
    {
        $stalled = new ProcessResult(124, '', '', 130_000, timedOut: true, timeoutKind: 'idle');
        $overran = new ProcessResult(124, '', '', 480_000, timedOut: true, timeoutKind: 'total');

        // Different problems: one stopped emitting, the other never finished.
        // The ledger keeps them apart because the fixes are different.
        self::assertSame('timeout (stalled)', $stalled->failureReason());
        self::assertSame('timeout', $overran->failureReason());
    }

    #[Test]
    public function a_nonzero_exit_carries_the_tail_of_stderr(): void
    {
        $result = new ProcessResult(2, '', "line one\nthe useful part", 100);

        self::assertStringContainsString('exit 2', (string)$result->failureReason());
        self::assertStringContainsString('the useful part', (string)$result->failureReason());
    }

    #[Test]
    public function a_successful_run_has_no_failure_reason(): void
    {
        self::assertNull((new ProcessResult(0, 'output', '', 100))->failureReason());
        self::assertTrue((new ProcessResult(0, 'output', '', 100))->isSuccessful());
    }

    #[Test]
    public function a_timed_out_run_is_not_successful_even_with_a_zero_exit_code(): void
    {
        // A killed process can still report 0; the timeout is the fact that matters.
        self::assertFalse((new ProcessResult(0, '', '', 480_000, timedOut: true))->isSuccessful());
    }
}
