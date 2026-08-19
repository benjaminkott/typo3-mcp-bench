<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Tests\Harness;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TYPO3\McpBench\Harness\ToolCall;

final class ToolCallPreviewTest extends TestCase
{
    #[Test]
    public function a_clipped_preview_is_still_valid_json(): void
    {
        // The reason the clipping happens per value: a reader gets the arguments
        // as fields, and a preview cut in the middle of its own encoding is a
        // fragment nothing can parse.
        $preview = ToolCall::preview([
            'command' => str_repeat('grep -rn riverside ', 40),
            'description' => 'Search the project',
        ]);

        $decoded = json_decode($preview, true);

        self::assertIsArray($decoded);
        self::assertArrayHasKey('command', $decoded);
        self::assertSame('Search the project', $decoded['description']);
        self::assertStringEndsWith('…', (string)$decoded['command']);
    }

    #[Test]
    public function arguments_beyond_the_budget_are_dropped_from_the_end(): void
    {
        // The first argument is almost always the one that says what the call
        // did, so what is lost is lost from the back.
        $preview = ToolCall::preview([
            'first' => str_repeat('a', 400),
            'second' => str_repeat('b', 400),
            'third' => str_repeat('c', 400),
        ]);

        $decoded = json_decode($preview, true);

        self::assertIsArray($decoded);
        self::assertArrayHasKey('first', $decoded);
        self::assertArrayNotHasKey('third', $decoded);
    }

    #[Test]
    public function slashes_are_readable_rather_than_escaped(): void
    {
        self::assertStringContainsString('2>/dev/null', ToolCall::preview(['command' => 'ls 2>/dev/null']));
    }

    #[Test]
    public function nothing_to_preview_stays_empty(): void
    {
        self::assertSame('', ToolCall::preview(null));
        self::assertSame('', ToolCall::preview([]));
    }
}
