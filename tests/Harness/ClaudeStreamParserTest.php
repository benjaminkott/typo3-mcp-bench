<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Tests\Harness;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TYPO3\McpBench\Harness\Adapter\ClaudeStreamParser;
use TYPO3\McpBench\Support\Fs;

final class ClaudeStreamParserTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . '/claude-stream-' . bin2hex(random_bytes(4)) . '.jsonl';
    }

    protected function tearDown(): void
    {
        Fs::remove($this->file);
    }

    #[Test]
    public function a_tool_call_is_paired_with_its_result_from_the_following_message(): void
    {
        $this->write([
            [
                'type' => 'assistant',
                'message' => [
                    'usage' => ['input_tokens' => 100, 'output_tokens' => 20],
                    'content' => [
                        ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'mcp__dev-companion__typo3_icon_lookup', 'input' => ['q' => 'actions-edit']],
                    ],
                ],
            ],
            [
                'type' => 'user',
                'message' => [
                    'content' => [
                        ['type' => 'tool_result', 'tool_use_id' => 'toolu_1', 'content' => [['type' => 'text', 'text' => str_repeat('y', 300)]]],
                    ],
                ],
            ],
            $this->resultEvent(),
        ]);

        $parsed = (new ClaudeStreamParser())->parse($this->file);

        self::assertCount(1, $parsed->toolCalls);
        self::assertSame('dev-companion', $parsed->toolCalls[0]->server);
        self::assertSame('typo3_icon_lookup', $parsed->toolCalls[0]->shortName());
        self::assertSame(300, $parsed->toolCalls[0]->outputBytes);
    }

    #[Test]
    public function the_result_event_is_authoritative_for_cost_and_turns(): void
    {
        $this->write([
            ['type' => 'assistant', 'message' => ['usage' => ['input_tokens' => 999], 'content' => []]],
            $this->resultEvent(cost: 0.42, turns: 7, text: 'the answer'),
        ]);

        $parsed = (new ClaudeStreamParser())->parse($this->file);

        self::assertSame(7, $parsed->turns);
        self::assertEqualsWithDelta(0.42, $parsed->usage->costUsd, 0.0001);
        self::assertSame('the answer', $parsed->answer);
    }

    #[Test]
    public function a_call_cut_off_before_its_result_is_still_counted(): void
    {
        $this->write([
            [
                'type' => 'assistant',
                'message' => [
                    'content' => [['type' => 'tool_use', 'id' => 'toolu_9', 'name' => 'mcp__dev-companion__typo3_task_guide', 'input' => []]],
                ],
            ],
        ]);

        $parsed = (new ClaudeStreamParser())->parse($this->file);

        self::assertCount(1, $parsed->toolCalls);
        self::assertTrue($parsed->toolCalls[0]->failed);
        self::assertSame(0, $parsed->toolCalls[0]->outputBytes);
    }

    #[Test]
    public function usage_falls_back_to_per_message_totals_when_the_run_was_killed(): void
    {
        $this->write([
            ['type' => 'assistant', 'message' => ['usage' => ['input_tokens' => 120, 'output_tokens' => 30], 'content' => []]],
            ['type' => 'assistant', 'message' => ['usage' => ['input_tokens' => 80, 'output_tokens' => 10], 'content' => []]],
        ]);

        $parsed = (new ClaudeStreamParser())->parse($this->file);

        self::assertSame(200, $parsed->usage->inputTokens);
        self::assertSame(40, $parsed->usage->outputTokens);
    }

    #[Test]
    public function a_skill_call_is_recorded_under_the_skill_it_started(): void
    {
        $this->write([
            [
                'type' => 'assistant',
                'message' => [
                    'content' => [[
                        'type' => 'tool_use',
                        'id' => 'toolu_2',
                        'name' => 'Skill',
                        'input' => ['skill' => 'typo3-content-element-development', 'args' => 'Add a subline field'],
                    ]],
                ],
            ],
            [
                'type' => 'user',
                'message' => [
                    'content' => [[
                        'type' => 'tool_result',
                        'tool_use_id' => 'toolu_2',
                        'content' => 'Launching skill: typo3-content-element-development',
                    ]],
                ],
            ],
            $this->resultEvent(),
        ]);

        $parsed = (new ClaudeStreamParser())->parse($this->file);

        self::assertCount(1, $parsed->toolCalls);
        self::assertTrue($parsed->toolCalls[0]->isSkill());
        self::assertFalse($parsed->toolCalls[0]->isMcp());
        self::assertSame('typo3-content-element-development', $parsed->toolCalls[0]->skill);
        self::assertSame('typo3-content-element-development', $parsed->toolCalls[0]->shortName());
    }

    #[Test]
    public function an_ordinary_tool_names_no_skill(): void
    {
        $this->write([
            [
                'type' => 'assistant',
                'message' => [
                    'content' => [['type' => 'tool_use', 'id' => 'toolu_3', 'name' => 'Bash', 'input' => ['command' => 'ls']]],
                ],
            ],
            [
                'type' => 'user',
                'message' => [
                    'content' => [['type' => 'tool_result', 'tool_use_id' => 'toolu_3', 'content' => 'composer.json']],
                ],
            ],
            $this->resultEvent(),
        ]);

        $parsed = (new ClaudeStreamParser())->parse($this->file);

        self::assertNull($parsed->toolCalls[0]->skill);
        self::assertFalse($parsed->toolCalls[0]->isSkill());
        self::assertSame('Bash', $parsed->toolCalls[0]->shortName());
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
    private function resultEvent(float $cost = 0.0, int $turns = 1, string $text = 'ok'): array
    {
        return [
            'type' => 'result',
            'num_turns' => $turns,
            'duration_ms' => 1234,
            'result' => $text,
            'total_cost_usd' => $cost,
            'usage' => ['input_tokens' => 10, 'output_tokens' => 5, 'cache_read_input_tokens' => 2],
        ];
    }
}
