<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Tests\Report;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TYPO3\McpBench\Report\Aggregator;
use TYPO3\McpBench\Storage\RunHandle;
use TYPO3\McpBench\Support\Fs;
use TYPO3\McpBench\Support\Json;

final class AggregatorTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/mcp-bench-run-' . bin2hex(random_bytes(4));
        Fs::ensureDirectory($this->dir);
    }

    protected function tearDown(): void
    {
        Fs::remove($this->dir);
    }

    #[Test]
    public function a_void_run_is_counted_but_never_folded_into_a_rate(): void
    {
        $this->ledger([
            $this->row(arm: 'h.m.full.t', passed: true),
            $this->row(arm: 'h.m.full.t', passed: false),
            $this->row(arm: 'h.m.full.t', passed: false, void: true),
        ]);

        $summary = (new Aggregator())->summarise($this->runHandle());

        self::assertSame(3, $summary['totals']['rows']);
        self::assertSame(1, $summary['totals']['void']);
        // 1 of 2 measured, not 1 of 3.
        self::assertSame(0.5, $summary['arms'][0]['success_rate']);
    }

    #[Test]
    public function the_delta_is_taken_against_the_control_sharing_harness_model_and_target(): void
    {
        $this->ledger([
            $this->row(arm: 'h.m.control.t', provision: 'control', control: true, passed: false),
            $this->row(arm: 'h.m.control.t', provision: 'control', control: true, passed: false),
            $this->row(arm: 'h.m.full.t', passed: true),
            $this->row(arm: 'h.m.full.t', passed: true),
        ]);

        $summary = (new Aggregator())->summarise($this->runHandle());
        $full = $this->armById($summary, 'h.m.full.t');

        self::assertSame('h.m.control.t', $full['delta_vs_control']['control_arm']);
        self::assertSame(1.0, $full['delta_vs_control']['success_rate']);
        self::assertNull($this->armById($summary, 'h.m.control.t')['delta_vs_control']);
    }

    #[Test]
    public function cost_per_success_is_null_rather_than_infinite_when_nothing_passed(): void
    {
        $this->ledger([$this->row(arm: 'h.m.full.t', passed: false, cost: 0.5)]);

        $summary = (new Aggregator())->summarise($this->runHandle());

        self::assertNull($summary['arms'][0]['cost_per_success']);
    }

    #[Test]
    public function the_tool_ledger_counts_a_run_once_however_often_a_tool_fired_in_it(): void
    {
        $this->ledger([
            $this->row(arm: 'h.m.full.t', passed: true, tools: [
                ['name' => 'dev_typo3_icon_lookup', 'short_name' => 'typo3_icon_lookup', 'server' => 'dev', 'output_bytes' => 100, 'failed' => false],
                ['name' => 'dev_typo3_icon_lookup', 'short_name' => 'typo3_icon_lookup', 'server' => 'dev', 'output_bytes' => 200, 'failed' => false],
            ]),
            $this->row(arm: 'h.m.full.t', passed: false, tools: [
                ['name' => 'dev_typo3_icon_lookup', 'short_name' => 'typo3_icon_lookup', 'server' => 'dev', 'output_bytes' => 50, 'failed' => false],
            ]),
        ]);

        $summary = (new Aggregator())->summarise($this->runHandle());
        $tool = $summary['tools'][0];

        self::assertSame(3, $tool['calls']);
        self::assertSame(2, $tool['runs']);
        self::assertSame(350, $tool['output_bytes']);
        self::assertSame(0.5, $tool['success_rate_when_used']);
    }

    #[Test]
    public function an_ungraded_row_does_not_count_as_a_failure(): void
    {
        $this->ledger([
            $this->row(arm: 'h.m.full.t', passed: true),
            $this->row(arm: 'h.m.full.t', passed: null, judgePending: true),
        ]);

        $summary = (new Aggregator())->summarise($this->runHandle());

        self::assertSame(1, $summary['arms'][0]['graded']);
        self::assertSame(1.0, $summary['arms'][0]['success_rate']);
        self::assertSame(1, $summary['totals']['judge_pending']);
    }

    #[Test]
    public function an_arm_that_answered_part_of_the_suite_is_not_reported_as_a_clean_sweep(): void
    {
        $this->ledger(
            [$this->row(arm: 'h.m.full.t', passed: true, case: 'first')],
            [
                ['id' => 'first', 'targets' => []],
                ['id' => 'second', 'targets' => []],
                ['id' => 'third', 'targets' => []],
            ],
        );

        $arm = $this->armById((new Aggregator())->summarise($this->runHandle()), 'h.m.full.t');

        // The rate itself is right — one of one — and on its own it reads as a
        // perfect score over the whole suite.
        self::assertSame(1.0, $arm['success_rate']);
        self::assertFalse($arm['complete']);
        self::assertSame(3, $arm['cases_expected']);
        self::assertSame(1, $arm['cases_graded']);
        self::assertSame(2, $arm['cases_missing']);
        self::assertSame(['second', 'third'], $arm['missing_cases']);
    }

    #[Test]
    public function a_case_awaiting_a_judge_is_pending_rather_than_missing(): void
    {
        $this->ledger(
            [
                $this->row(arm: 'h.m.full.t', passed: true, case: 'first'),
                $this->row(arm: 'h.m.full.t', passed: null, judgePending: true, case: 'second'),
            ],
            [['id' => 'first', 'targets' => []], ['id' => 'second', 'targets' => []]],
        );

        $arm = $this->armById((new Aggregator())->summarise($this->runHandle()), 'h.m.full.t');

        // Both are unanswered, and they are fixed differently: one needs the
        // judge to run, the other needs the sweep to.
        self::assertSame(1, $arm['cases_pending']);
        self::assertSame(0, $arm['cases_missing']);
        self::assertFalse($arm['complete']);
    }

    #[Test]
    public function a_case_this_target_was_never_asked_is_not_held_against_it(): void
    {
        $this->ledger(
            [$this->row(arm: 'h.m.full.t', passed: true, case: 'first')],
            [['id' => 'first', 'targets' => []], ['id' => 'elsewhere', 'targets' => ['other-target']]],
        );

        $arm = $this->armById((new Aggregator())->summarise($this->runHandle()), 'h.m.full.t');

        self::assertSame(1, $arm['cases_expected']);
        self::assertTrue($arm['complete']);
    }

    #[Test]
    public function the_delta_is_taken_over_the_cases_both_arms_answered(): void
    {
        $this->ledger(
            [
                $this->row(arm: 'h.m.control.t', provision: 'control', control: true, passed: true, case: 'first'),
                $this->row(arm: 'h.m.control.t', provision: 'control', control: true, passed: false, case: 'second'),
                $this->row(arm: 'h.m.full.t', passed: true, case: 'first'),
            ],
            [['id' => 'first', 'targets' => []], ['id' => 'second', 'targets' => []]],
        );

        $delta = $this->armById((new Aggregator())->summarise($this->runHandle()), 'h.m.full.t')['delta_vs_control'];

        // Subtracting the headline rates would say the provision gained fifty
        // points, out of a single case the control also passed.
        self::assertSame(1, $delta['shared_cases']);
        self::assertSame(0.0, $delta['success_rate']);
    }

    #[Test]
    public function an_arm_sharing_no_answered_case_with_its_control_gets_no_delta(): void
    {
        $this->ledger(
            [
                $this->row(arm: 'h.m.control.t', provision: 'control', control: true, passed: false, case: 'first'),
                $this->row(arm: 'h.m.full.t', passed: true, case: 'second'),
            ],
            [['id' => 'first', 'targets' => []], ['id' => 'second', 'targets' => []]],
        );

        $delta = $this->armById((new Aggregator())->summarise($this->runHandle()), 'h.m.full.t')['delta_vs_control'];

        self::assertSame(0, $delta['shared_cases']);
        self::assertNull($delta['success_rate']);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param list<array<string, mixed>> $cases what the run asked, as the manifest records it
     */
    private function ledger(array $rows, array $cases = []): void
    {
        $out = '';
        foreach ($rows as $row) {
            $out .= Json::encode($row) . "\n";
        }
        Fs::write($this->dir . '/ledger.jsonl', $out);
        Json::writeFile($this->dir . '/manifest.json', ['label' => 'test', 'cases' => $cases]);
    }

    private function runHandle(): RunHandle
    {
        return new RunHandle('test-run', $this->dir, $this->dir . '/streams', new \DateTimeImmutable('2026-01-01T00:00:00+00:00'));
    }

    /**
     * @param array<string, mixed> $summary
     *
     * @return array<string, mixed>
     */
    private function armById(array $summary, string $id): array
    {
        foreach ($summary['arms'] as $arm) {
            if ($arm['id'] === $id) {
                return $arm;
            }
        }
        self::fail(sprintf('no arm %s in summary', $id));
    }

    #[Test]
    public function two_skills_started_through_the_same_tool_stay_two_rows(): void
    {
        $this->ledger([
            $this->row(arm: 'h.m.full.t', passed: true, tools: [
                ['name' => 'Skill', 'short_name' => 'typo3-extension-testing', 'skill' => 'typo3-extension-testing', 'output_bytes' => 50, 'failed' => false],
                ['name' => 'Skill', 'short_name' => 'typo3-content-element-development', 'skill' => 'typo3-content-element-development', 'output_bytes' => 50, 'failed' => false],
            ]),
        ]);

        $summary = (new Aggregator())->summarise($this->runHandle());
        $skills = array_values(array_filter($summary['tools'], static fn (array $t): bool => $t['is_skill'] === true));

        self::assertCount(2, $skills);
        self::assertSame(1, $skills[0]['calls']);
        self::assertFalse($skills[0]['is_mcp']);
    }

    /**
     * @param list<array<string, mixed>> $tools
     *
     * @return array<string, mixed>
     */
    private function row(
        string $arm,
        ?bool $passed = true,
        string $provision = 'full',
        bool $control = false,
        bool $void = false,
        bool $judgePending = false,
        float $cost = 0.01,
        array $tools = [],
        string $case = 'example',
    ): array {
        return [
            'run_id' => 'test-run',
            'case' => $case,
            'case_title' => 'Example',
            'family' => 'lookup',
            'rep' => 1,
            'arm' => $arm,
            'arm_label' => $provision,
            'harness' => 'h',
            'model' => 'm',
            'provision' => $provision,
            'target' => 't',
            'is_control' => $control,
            'ok' => !$void,
            'void' => $void,
            'passed' => $passed,
            'hallucinated' => false,
            'judge_pending' => $judgePending,
            'turns' => 3,
            'duration_ms' => 1000,
            'cost_usd' => $cost,
            'total_input_tokens' => 1000,
            'output_tokens' => 100,
            'mcp_calls' => count($tools),
            'tool_output_bytes' => 0,
            'tools' => $tools,
        ];
    }
}
