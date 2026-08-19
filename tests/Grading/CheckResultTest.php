<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Tests\Grading;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TYPO3\McpBench\Grading\CheckResult;

final class CheckResultTest extends TestCase
{
    #[Test]
    public function terminal_colours_do_not_enter_the_record(): void
    {
        // A check script that colours its own failure would otherwise write
        // escape sequences into the committed ledger, where a browser renders
        // them as boxes and a reader has to look past them.
        $check = new CheckResult('script', false, "\e[31mFailed to execute\e[0m: exit 1");

        self::assertSame('Failed to execute: exit 1', $check->detail);
    }

    #[Test]
    public function plain_detail_is_untouched(): void
    {
        self::assertSame('exit 0', (new CheckResult('script', true, 'exit 0'))->detail);
    }
}
