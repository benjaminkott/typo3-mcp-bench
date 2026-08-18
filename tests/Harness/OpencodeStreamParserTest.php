<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Tests\Harness;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TYPO3\McpBench\Harness\Adapter\OpencodeStreamParser;
use TYPO3\McpBench\Support\Fs;

final class OpencodeStreamParserTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . '/opencode-stream-' . bin2hex(random_bytes(4)) . '.jsonl';
    }

    protected function tearDown(): void
    {
        Fs::remove($this->file);
    }

    #[Test]
    public function totals_are_summed_across_steps_because_there_is_no_result_event(): void
    {
        $this->write([
            $this->stepFinish(input: 100, output: 10, cacheRead: 5, cost: 0.01),
            $this->stepFinish(input: 200, output: 20, cacheRead: 7, cost: 0.02),
        ]);

        $parsed = (new OpencodeStreamParser())->parse($this->file);

        self::assertSame(2, $parsed->turns);
        self::assertSame(300, $parsed->usage->inputTokens);
        self::assertSame(30, $parsed->usage->outputTokens);
        self::assertSame(12, $parsed->usage->cacheReadTokens);
        self::assertEqualsWithDelta(0.03, $parsed->usage->costUsd, 0.0001);
    }

    #[Test]
    public function the_answer_is_every_text_part_of_the_last_assistant_message(): void
    {
        $this->write([
            ['type' => 'text', 'part' => ['messageID' => 'm1', 'text' => 'thinking out loud']],
            ['type' => 'text', 'part' => ['messageID' => 'm2', 'text' => 'first half']],
            ['type' => 'text', 'part' => ['messageID' => 'm2', 'text' => 'second half']],
            $this->stepFinish(),
        ]);

        $parsed = (new OpencodeStreamParser())->parse($this->file);

        // Not just the last part, and not every part ever emitted.
        self::assertSame("first half\nsecond half", $parsed->answer);
    }

    #[Test]
    public function a_tool_call_carries_its_own_result_bytes(): void
    {
        $this->write([
            [
                'type' => 'tool_use',
                'part' => [
                    'tool' => 'dev-companion_typo3_configuration_lookup',
                    'state' => ['input' => ['path' => 'SYS/displayErrors'], 'output' => str_repeat('x', 512)],
                ],
            ],
            $this->stepFinish(),
        ]);

        $parsed = (new OpencodeStreamParser())->parse($this->file, ['dev-companion']);

        self::assertCount(1, $parsed->toolCalls);
        self::assertSame('dev-companion', $parsed->toolCalls[0]->server);
        self::assertSame('typo3_configuration_lookup', $parsed->toolCalls[0]->shortName());
        self::assertSame(512, $parsed->toolCalls[0]->outputBytes);
    }

    #[Test]
    public function a_built_in_tool_is_not_attributed_to_a_server(): void
    {
        $this->write([
            ['type' => 'tool_use', 'part' => ['tool' => 'read', 'state' => ['output' => 'file contents']]],
            $this->stepFinish(),
        ]);

        $parsed = (new OpencodeStreamParser())->parse($this->file, ['dev-companion']);

        self::assertNull($parsed->toolCalls[0]->server);
        self::assertFalse($parsed->toolCalls[0]->isMcp());
    }

    #[Test]
    public function a_truncated_stream_yields_zero_turns_rather_than_a_wrong_total(): void
    {
        Fs::write($this->file, "{\"type\":\"text\",\"part\":{\"messageID\":\"m1\",\"text\":\"half a li");

        $parsed = (new OpencodeStreamParser())->parse($this->file);

        self::assertSame(0, $parsed->turns);
    }

    /** @param list<array<string, mixed>> $events */
    private function write(array $events): void
    {
        $lines = '';
        foreach ($events as $event) {
            $lines .= json_encode($event) . "\n";
        }
        Fs::write($this->file, $lines);
    }

    /** @return array<string, mixed> */
    private function stepFinish(int $input = 0, int $output = 0, int $cacheRead = 0, float $cost = 0.0): array
    {
        return [
            'type' => 'step_finish',
            'timestamp' => 1_700_000_000,
            'part' => [
                'cost' => $cost,
                'tokens' => ['input' => $input, 'output' => $output, 'cache' => ['read' => $cacheRead, 'write' => 0]],
            ],
        ];
    }
}
