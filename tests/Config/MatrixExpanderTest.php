<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Tests\Config;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TYPO3\McpBench\Config\Arm;
use TYPO3\McpBench\Config\BenchConfig;
use TYPO3\McpBench\Config\HarnessConfig;
use TYPO3\McpBench\Config\JudgeSettings;
use TYPO3\McpBench\Config\MatrixConfig;
use TYPO3\McpBench\Config\MatrixExpander;
use TYPO3\McpBench\Config\ModelConfig;
use TYPO3\McpBench\Config\ProvisionConfig;
use TYPO3\McpBench\Config\RunSettings;
use TYPO3\McpBench\Config\SuiteConfig;
use TYPO3\McpBench\Config\TargetConfig;
use TYPO3\McpBench\Support\BenchException;

final class MatrixExpanderTest extends TestCase
{
    #[Test]
    public function the_cross_product_is_the_arm_list(): void
    {
        $arms = (new MatrixExpander())->expand($this->config(new MatrixConfig(
            harnesses: ['opencode'],
            models: ['fast'],
            provisions: ['control', 'full'],
            targets: ['t'],
        )));

        self::assertSame(
            ['opencode.fast.control.t', 'opencode.fast.full.t'],
            array_map(static fn (Arm $a): string => $a->id(), $arms),
        );
    }

    #[Test]
    public function a_model_never_produces_an_arm_on_a_harness_it_cannot_run_on(): void
    {
        $arms = (new MatrixExpander())->expand($this->config(new MatrixConfig(
            harnesses: ['opencode', 'claude'],
            models: ['fast'],
            provisions: ['control'],
            targets: ['t'],
        )));

        self::assertSame(['opencode.fast.control.t'], array_map(static fn (Arm $a): string => $a->id(), $arms));
    }

    #[Test]
    public function exclude_drops_a_named_combination_and_omitted_keys_are_wildcards(): void
    {
        $arms = (new MatrixExpander())->expand($this->config(new MatrixConfig(
            harnesses: ['opencode'],
            models: ['fast'],
            provisions: ['control', 'full'],
            targets: ['t'],
            exclude: [['provision' => 'full']],
        )));

        self::assertSame(['opencode.fast.control.t'], array_map(static fn (Arm $a): string => $a->id(), $arms));
    }

    #[Test]
    public function an_empty_expansion_is_an_error_rather_than_a_silent_no_op(): void
    {
        $this->expectException(BenchException::class);
        $this->expectExceptionMessageMatches('/expanded to zero arms/');

        (new MatrixExpander())->expand(
            $this->config(new MatrixConfig(harnesses: ['claude'], models: ['fast'], provisions: ['control'], targets: ['t'])),
        );
    }

    #[Test]
    public function the_control_arm_matched_is_the_one_sharing_harness_model_and_target(): void
    {
        $expander = new MatrixExpander();
        $arms = $expander->expand($this->config(new MatrixConfig(
            harnesses: ['opencode'],
            models: ['fast', 'slow'],
            provisions: ['control', 'full'],
            targets: ['t'],
        )));

        $full = array_values(array_filter($arms, static fn (Arm $a): bool => $a->id() === 'opencode.slow.full.t'))[0];
        $control = $expander->controlFor($full, $arms);

        // Not the control arm of the *other* model: the delta must isolate the
        // provision, not carry a model change with it.
        self::assertNotNull($control);
        self::assertSame('opencode.slow.control.t', $control->id());
    }

    #[Test]
    public function a_command_line_override_replaces_an_axis_the_committed_matrix_pins(): void
    {
        $arms = (new MatrixExpander())->expand(
            $this->config(new MatrixConfig(harnesses: ['opencode'], models: ['fast'], provisions: ['control'], targets: ['t'])),
            override: new MatrixConfig(provisions: ['full']),
        );

        // The override replaced the provision axis, and the control came back
        // with it: see below.
        self::assertSame(
            ['opencode.fast.full.t', 'opencode.fast.control.t'],
            array_map(static fn (Arm $a): string => $a->id(), $arms),
        );
    }

    #[Test]
    public function a_measured_arm_brings_its_own_control(): void
    {
        $arms = (new MatrixExpander())->expand(
            $this->config(new MatrixConfig(harnesses: ['opencode'], models: ['fast'], provisions: ['full'], targets: ['t'])),
        );

        // Asking for one provision alone is the natural way to say "how does
        // this tool do", and on its own it measures against nothing. Borrowing
        // a control from another run would fold in a different machine and a
        // different day, so the pair is completed here instead.
        self::assertSame(
            ['opencode.fast.full.t', 'opencode.fast.control.t'],
            array_map(static fn (Arm $a): string => $a->id(), $arms),
        );
    }

    #[Test]
    public function naming_exact_arms_runs_exactly_those(): void
    {
        $arms = (new MatrixExpander())->expand(
            $this->config(new MatrixConfig(harnesses: ['opencode'], models: ['fast'], provisions: ['control', 'full'], targets: ['t'])),
            onlyArms: ['opencode.fast.full.t'],
        );

        // `--arm` is the deliberate way to run one arm on its own — re-running a
        // single failed row should not drag a control along with it.
        self::assertSame(['opencode.fast.full.t'], array_map(static fn (Arm $a): string => $a->id(), $arms));
    }

    private function config(MatrixConfig $matrix): BenchConfig
    {
        return new BenchConfig(
            harnesses: [
                'opencode' => new HarnessConfig('opencode', 'opencode', 'opencode'),
                'claude' => new HarnessConfig('claude', 'claude', 'claude'),
            ],
            models: [
                'fast' => new ModelConfig('fast', 'provider/fast', ['opencode']),
                'slow' => new ModelConfig('slow', 'provider/slow', ['opencode']),
            ],
            mcpServers: [],
            skillSets: [],
            subjects: [],
            provisions: [
                'control' => new ProvisionConfig('control'),
                // Carries a server, so it is genuinely not a control arm —
                // otherwise controlFor() would match it by accident.
                'full' => new ProvisionConfig('full', mcp: ['dev']),
            ],
            targets: ['t' => new TargetConfig('t', 'directory')],
            suites: ['full' => new SuiteConfig('full')],
            matrix: $matrix,
            run: new RunSettings(),
            judge: new JudgeSettings(),
            sourceFile: 'bench.yaml',
        );
    }
}
