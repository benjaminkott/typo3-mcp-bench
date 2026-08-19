<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Tests\Report;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TYPO3\McpBench\Report\SuiteGuard;
use TYPO3\McpBench\Storage\RunHandle;
use TYPO3\McpBench\Support\Fs;

/**
 * These are the mistakes the fingerprint cannot catch, because models,
 * harnesses and subjects are the axes contributors are meant to differ on. What
 * is checked here is differing while claiming the same name.
 */
final class SuiteGuardTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/mcp-bench-pool-' . bin2hex(random_bytes(4));
        Fs::ensureDirectory($this->root);
    }

    protected function tearDown(): void
    {
        Fs::remove($this->root);
    }

    #[Test]
    public function runs_that_agree_may_be_pooled(): void
    {
        $pool = [
            $this->runWith('a', ['models' => ['m' => ['id' => 'x', 'effort' => 'medium']]]),
            $this->runWith('b', ['models' => ['m' => ['id' => 'x', 'effort' => 'medium']]]),
        ];

        self::assertSame([], (new SuiteGuard())->problems($pool));
    }

    #[Test]
    public function one_model_name_may_not_mean_two_reasoning_budgets(): void
    {
        // The arm id is harness.model.provision.target, so these rows merge into
        // one arm whose median covers two different experiments.
        $pool = [
            $this->runWith('a', ['models' => ['m' => ['id' => 'x', 'effort' => 'medium']]]),
            $this->runWith('b', ['models' => ['m' => ['id' => 'x', 'effort' => 'high']]]),
        ];

        $problems = (new SuiteGuard())->problems($pool);

        self::assertCount(1, $problems);
        self::assertStringContainsString('model "m" is defined differently', $problems[0]);
    }

    #[Test]
    public function one_subject_name_may_not_mean_two_revisions(): void
    {
        $pool = [
            $this->runWith('a', ['subjects' => ['tool' => ['version' => 'aaaa']]]),
            $this->runWith('b', ['subjects' => ['tool' => ['version' => 'bbbb']]]),
        ];

        $problems = (new SuiteGuard())->problems($pool);

        self::assertCount(1, $problems);
        self::assertStringContainsString('two subjects with two names', $problems[0]);
    }

    #[Test]
    public function a_pool_graded_by_two_judges_is_refused(): void
    {
        $pool = [
            $this->runWith('a', ['judge' => ['enabled' => true, 'model' => 'cheap']]),
            $this->runWith('b', ['judge' => ['enabled' => true, 'model' => 'expensive']]),
        ];

        self::assertStringContainsString('more than one judge', (new SuiteGuard())->problems($pool)[0]);
    }

    #[Test]
    public function a_run_with_judging_disabled_does_not_disagree_with_anyone(): void
    {
        // It carries no verdict that could differ, and refusing it would block
        // pooling a sweep of pure lookup cases with anybody.
        $pool = [
            $this->runWith('a', ['judge' => ['enabled' => true, 'model' => 'cheap']]),
            $this->runWith('b', ['judge' => ['enabled' => false]]),
        ];

        self::assertSame([], (new SuiteGuard())->problems($pool));
    }

    /** @param array<string, mixed> $manifest */
    private function runWith(string $id, array $manifest): RunHandle
    {
        $directory = $this->root . '/' . $id;
        Fs::ensureDirectory($directory);
        $handle = new RunHandle($id, $directory, $directory, new \DateTimeImmutable('2026-01-01T00:00:00+00:00'));
        $handle->writeManifest($manifest);

        return $handle;
    }
}
