<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Tests\Sandbox;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TYPO3\McpBench\Sandbox\Sandbox;
use TYPO3\McpBench\Support\Fs;
use TYPO3\McpBench\Support\Paths;

final class SandboxTest extends TestCase
{
    private string $scratch;
    private string $root;

    // Sandboxes are built *beside* the repository root, so the scratch has to be
    // the level above it or the test writes into a shared /tmp/riverside and
    // leaves it there.
    protected function setUp(): void
    {
        $this->scratch = sys_get_temp_dir() . '/bench-sandbox-' . bin2hex(random_bytes(4));
        $this->root = $this->scratch . '/repo';
        Fs::ensureDirectory($this->root);
    }

    protected function tearDown(): void
    {
        Fs::remove($this->scratch);
    }

    #[Test]
    public function nothing_on_the_way_to_home_names_the_run_or_the_arm(): void
    {
        $sandbox = Sandbox::create($this->paths(), '2026-08-19T024919Z--opus-full', 'claude.opus-5.dev-companion.typo3-14', null);

        // Read as `$HOME`, out of a stack trace or an error message, the whole
        // path is what an agent sees — so it is the whole path that has to be
        // silent, not merely its last segment.
        foreach (['opus-full', 'dev-companion', 'opus-5', 'claude', 'typo3-14', '2026-08-19'] as $tell) {
            self::assertStringNotContainsString($tell, $sandbox->home, sprintf('"%s" is legible in $HOME', $tell));
            self::assertStringNotContainsString($tell, $sandbox->tmp, sprintf('"%s" is legible in TMPDIR', $tell));
        }
    }

    #[Test]
    public function the_same_run_and_arm_come_back_to_the_same_directory(): void
    {
        $first = Sandbox::create($this->paths(), 'run-1', 'arm-a', null);
        $second = Sandbox::create($this->paths(), 'run-1', 'arm-a', null);
        $other = Sandbox::create($this->paths(), 'run-1', 'arm-b', null);

        self::assertSame($first->home, $second->home);
        self::assertNotSame($first->home, $other->home);
    }

    #[Test]
    public function the_directory_is_recorded_so_a_failure_is_still_findable(): void
    {
        $sandbox = Sandbox::create($this->paths(), 'run-1', 'arm-a', null);

        self::assertNotSame('', $sandbox->directory);
        self::assertStringContainsString($sandbox->directory, $sandbox->home);
    }

    private function paths(): Paths
    {
        return Paths::fromRepositoryRoot($this->root);
    }
}
