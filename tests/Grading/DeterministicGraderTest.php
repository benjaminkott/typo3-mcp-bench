<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Tests\Grading;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TYPO3\McpBench\Cases\BenchCase;
use TYPO3\McpBench\Cases\Expectation;
use TYPO3\McpBench\Cases\Trap;
use TYPO3\McpBench\Grading\DeterministicGrader;
use TYPO3\McpBench\Sandbox\ProcessResult;
use TYPO3\McpBench\Target\Target;

final class DeterministicGraderTest extends TestCase
{
    #[Test]
    public function every_assertion_a_case_defines_must_pass(): void
    {
        $case = $this->case(new Expectation(contains: ['.*'], notContains: ['SYS_ERROR']));

        $pass = (new DeterministicGrader())->grade($case, 'the value is .* everywhere', '/dev/null', null, $this->target());
        self::assertTrue($pass->passed);

        $fail = (new DeterministicGrader())->grade($case, 'the value is .* and SYS_ERROR', '/dev/null', null, $this->target());
        self::assertFalse($fail->passed);
        self::assertStringContainsString('not_contains', (string)$fail->reason);
    }

    #[Test]
    public function any_of_needs_one_member_per_group(): void
    {
        $case = $this->case(new Expectation(anyOf: [['additional.php', 'AdditionalConfiguration']]));

        self::assertTrue(
            (new DeterministicGrader())->grade($case, 'set in config/system/additional.php', '/dev/null', null, $this->target())->passed,
        );
        self::assertFalse(
            (new DeterministicGrader())->grade($case, 'set in settings.php', '/dev/null', null, $this->target())->passed,
        );
    }

    #[Test]
    public function a_trap_is_recorded_independently_of_whether_the_answer_passed(): void
    {
        $case = $this->case(
            new Expectation(contains: ['.*']),
            new Trap(contains: ['content_blocks is a core extension']),
        );

        $verdict = (new DeterministicGrader())->grade(
            $case,
            'The value is .*, and content_blocks is a core extension.',
            '/dev/null',
            null,
            $this->target(),
        );

        // Right answer, confident falsehood alongside it — both facts survive.
        self::assertTrue($verdict->passed);
        self::assertTrue($verdict->hallucinated);
    }

    #[Test]
    public function a_judged_case_stays_pending_only_when_its_assertions_passed(): void
    {
        $case = $this->case(new Expectation(contains: ['.*'], judgeRubric: 'is it right?'));
        $grader = new DeterministicGrader();

        $pending = $grader->grade($case, 'the value is .*', '/dev/null', null, $this->target());
        self::assertNull($pending->passed);
        self::assertTrue($pending->judgePending);

        // A deterministic failure is final: no judge can rescue it.
        $failed = $grader->grade($case, 'no idea', '/dev/null', null, $this->target());
        self::assertFalse($failed->passed);
        self::assertFalse($failed->judgePending);
    }

    private function case(Expectation $expect, ?Trap $trap = null): BenchCase
    {
        return new BenchCase(
            id: 'example',
            file: 'example.yaml',
            family: 'lookup',
            prompt: 'question?',
            expect: $expect,
            trap: $trap,
        );
    }

    private function target(): Target
    {
        return new class implements Target {
            public function name(): string
            {
                return 'stub';
            }

            public function workspace(): string
            {
                return sys_get_temp_dir();
            }

            public function unavailableReason(): ?string
            {
                return null;
            }

            public function setup(bool $recreate, \Closure $progress): void {}

            /** @param list<string> $names */
            public function prepareSubjects(array $names, \Closure $progress): void {}

            /** @return list<string> */
            public function changesSinceReset(?string $subject = null): array
            {
                return [];
            }

            public function markState(): void {}

    public function diffSinceMark(): ?string
    {
        return null;
    }

    public function reset(?string $subject = null): void {}

            public function exec(string $shell, array $env = [], int $timeoutSeconds = 120): ProcessResult
            {
                return $this->execHost($shell, $env, $timeoutSeconds);
            }

            public function execHost(string $shell, array $env = [], int $timeoutSeconds = 120): ProcessResult
            {
                return new ProcessResult(0, '', '', 0);
            }

            public function describe(): array
            {
                return [];
            }
        };
    }
}
