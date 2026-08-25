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

    #[Test]
    public function a_call_costs_what_the_next_turn_shows_the_context_grew_by(): void
    {
        $this->write([
            $this->turn('msg_1', prompt: 1000, calls: [['toolu_1', 'Bash']]),
            $this->toolResults(['toolu_1' => 'ok']),
            $this->turn('msg_2', prompt: 1500, calls: [['toolu_2', 'Bash']]),
            $this->toolResults(['toolu_2' => 'ok']),
            $this->turn('msg_3', prompt: 1900, calls: []),
            $this->resultEvent(),
        ]);

        $parsed = (new ClaudeStreamParser())->parse($this->file);

        self::assertSame(500, $parsed->toolCalls[0]->contextTokens);
        self::assertSame(400, $parsed->toolCalls[1]->contextTokens);
    }

    #[Test]
    public function two_calls_in_one_turn_share_that_turn_and_say_so(): void
    {
        $this->write([
            $this->turn('msg_1', prompt: 1000, calls: [['toolu_1', 'Bash'], ['toolu_2', 'Bash']]),
            $this->toolResults(['toolu_1' => 'ok', 'toolu_2' => 'ok']),
            $this->turn('msg_2', prompt: 1600, calls: []),
            $this->resultEvent(),
        ]);

        $parsed = (new ClaudeStreamParser())->parse($this->file);

        self::assertSame(300, $parsed->toolCalls[0]->contextTokens);
        self::assertSame(300, $parsed->toolCalls[1]->contextTokens);
        self::assertSame(2, $parsed->toolCalls[0]->stepCalls);
    }

    #[Test]
    public function a_last_call_has_no_turn_after_it_to_be_measured_against(): void
    {
        $this->write([
            $this->turn('msg_1', prompt: 1000, calls: [['toolu_1', 'Bash']]),
            $this->toolResults(['toolu_1' => 'ok']),
            $this->resultEvent(),
        ]);

        $parsed = (new ClaudeStreamParser())->parse($this->file);

        self::assertNull($parsed->toolCalls[0]->contextTokens);
    }

    #[Test]
    public function one_turn_split_across_events_is_counted_once(): void
    {
        // A message arrives as one event per content block, each carrying the
        // same message-level usage. Summing the events would bill it twice.
        $split = [
            'type' => 'assistant',
            'message' => [
                'id' => 'msg_1',
                'usage' => ['input_tokens' => 120, 'output_tokens' => 30],
                'content' => [['type' => 'text', 'text' => 'thinking out loud']],
            ],
        ];
        $this->write([$split, $split, $split]);

        $parsed = (new ClaudeStreamParser())->parse($this->file);

        self::assertSame(120, $parsed->usage->inputTokens);
        self::assertSame(30, $parsed->usage->outputTokens);
    }

    #[Test]
    public function what_a_call_answered_is_kept_beside_it(): void
    {
        $this->write([
            $this->turn('msg_1', prompt: 1000, calls: [['toolu_1', 'Bash']]),
            $this->toolResults(['toolu_1' => 'composer.json']),
            $this->resultEvent(),
        ]);

        $parsed = (new ClaudeStreamParser())->parse($this->file);

        self::assertCount(1, $parsed->toolOutputs);
        self::assertSame(1, $parsed->toolOutputs[0]->n);
        self::assertSame('composer.json', $parsed->toolOutputs[0]->text);
        self::assertFalse($parsed->toolOutputs[0]->truncated);
    }

    #[Test]
    public function an_answer_too_large_to_commit_is_cut_and_says_so(): void
    {
        $this->write([
            $this->turn('msg_1', prompt: 1000, calls: [['toolu_1', 'Bash']]),
            $this->toolResults(['toolu_1' => str_repeat('x', 20000)]),
            $this->resultEvent(),
        ]);

        $parsed = (new ClaudeStreamParser())->parse($this->file);

        self::assertTrue($parsed->toolOutputs[0]->truncated);
        self::assertSame(16384, \strlen($parsed->toolOutputs[0]->text));
        // The row still reports what the tool really returned.
        self::assertSame(20000, $parsed->toolCalls[0]->outputBytes);
    }

    #[Test]
    public function a_failed_run_reports_what_went_wrong_not_the_subtype(): void
    {
        // A CLI that cannot authenticate says so in `result` while `subtype`
        // stays "success". Reporting the subtype turns a 401 into the void
        // reason "invocation-failed: success", which names nothing.
        $this->write([
            ['type' => 'system', 'subtype' => 'api_retry', 'attempt' => 1, 'error_status' => 401, 'error' => 'authentication_failed'],
            [
                'type' => 'result',
                'subtype' => 'success',
                'is_error' => true,
                'num_turns' => 1,
                'total_cost_usd' => 0,
                'result' => 'Failed to authenticate. API Error: 401 OAuth access token has been revoked.',
            ],
        ]);

        $parsed = (new ClaudeStreamParser())->parse($this->file);

        self::assertSame('Failed to authenticate. API Error: 401 OAuth access token has been revoked.', $parsed->error);
    }

    #[Test]
    public function a_failure_without_a_message_falls_back_to_the_subtype(): void
    {
        $this->write([
            ['type' => 'result', 'subtype' => 'error_max_turns', 'is_error' => true, 'num_turns' => 40, 'result' => ''],
        ]);

        self::assertSame('error_max_turns', (new ClaudeStreamParser())->parse($this->file)->error);
    }

    /**
     * @param list<array{0: string, 1: string}> $calls
     *
     * @return array<string, mixed>
     */
    private function turn(string $id, int $prompt, array $calls): array
    {
        return [
            'type' => 'assistant',
            'message' => [
                'id' => $id,
                'usage' => ['input_tokens' => $prompt],
                'content' => array_map(
                    static fn (array $call): array => [
                        'type' => 'tool_use',
                        'id' => $call[0],
                        'name' => $call[1],
                        'input' => [],
                    ],
                    $calls,
                ),
            ],
        ];
    }

    /**
     * @param array<string, string> $results
     *
     * @return array<string, mixed>
     */
    private function toolResults(array $results): array
    {
        $content = [];
        foreach ($results as $id => $text) {
            $content[] = ['type' => 'tool_result', 'tool_use_id' => $id, 'content' => $text];
        }

        return ['type' => 'user', 'message' => ['content' => $content]];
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
