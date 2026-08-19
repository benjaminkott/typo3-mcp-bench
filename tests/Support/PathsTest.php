<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Tests\Support;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TYPO3\McpBench\Support\BenchException;
use TYPO3\McpBench\Support\Paths;

final class PathsTest extends TestCase
{
    private Paths $paths;

    protected function setUp(): void
    {
        $this->paths = Paths::fromRepositoryRoot(\dirname(__DIR__, 2));
    }

    #[Test]
    public function relative_paths_resolve_against_the_repository_root(): void
    {
        self::assertSame(
            $this->paths->root . '/targets/typo3-13',
            $this->paths->resolve('target', 'targets/typo3-13'),
        );
    }

    #[Test]
    public function traversal_out_of_the_repository_is_refused(): void
    {
        $this->expectException(BenchException::class);
        $this->expectExceptionMessageMatches('/points outside the benchmark repository/');
        $this->paths->resolve('target', '../somewhere-else');
    }

    #[Test]
    public function a_sibling_directory_disguised_by_a_prefix_is_still_outside(): void
    {
        // /repo-evil starts with the same characters as /repo but is not inside it.
        $this->expectException(BenchException::class);
        $this->paths->resolve('target', $this->paths->root . '-evil/data');
    }

    #[Test]
    public function external_paths_resolve_without_containment(): void
    {
        $resolved = $this->paths->external($this->paths->root . '/../elsewhere');
        self::assertSame(\dirname($this->paths->root) . '/elsewhere', $resolved);
    }

    #[Test]
    public function a_target_path_resolves_beside_the_repository(): void
    {
        self::assertSame(
            \dirname($this->paths->root) . '/riverside/typo3-14',
            $this->paths->targetPath('target', 'typo3-14'),
        );
    }

    #[Test]
    public function a_target_inside_the_repository_is_refused(): void
    {
        // The inversion is the point: the agent reads its own working directory,
        // and every path in this checkout names the experiment.
        $this->expectException(BenchException::class);
        $this->expectExceptionMessageMatches('/inside the benchmark repository/');
        $this->paths->targetPath('target', $this->paths->root . '/targets/typo3-14');
    }

    #[Test]
    public function missing_components_resolve_lexically(): void
    {
        self::assertSame(
            $this->paths->root . '/var/does/not/exist',
            $this->paths->resolve('scratch', 'var/./does/../does/not/exist'),
        );
    }
}
