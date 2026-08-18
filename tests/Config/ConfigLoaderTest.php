<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Tests\Config;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TYPO3\McpBench\Config\ConfigLoader;
use TYPO3\McpBench\Support\BenchException;
use TYPO3\McpBench\Support\Fs;
use TYPO3\McpBench\Support\Paths;

final class ConfigLoaderTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/mcp-bench-config-' . bin2hex(random_bytes(4));
        Fs::ensureDirectory($this->root);
    }

    protected function tearDown(): void
    {
        Fs::remove($this->root);
    }

    #[Test]
    public function a_var_written_in_terms_of_another_is_resolved_before_use(): void
    {
        $config = $this->load(<<<'YAML'
            vars:
              REPO: ${bench_root}/../server
              BIN: ${REPO}/bin/server
            harnesses:
              opencode: {adapter: opencode}
            models:
              m: {id: provider/model, harness: opencode}
            mcp:
              s:
                transport: stdio
                command: [php, "${BIN}"]
            provisions:
              full: {mcp: [s]}
            targets:
              t: {driver: directory}
            matrix:
              harness: [opencode]
              model: [m]
              provision: [full]
              target: [t]
            YAML);

        self::assertSame(
            ['php', $this->root . '/../server/bin/server'],
            $config->mcpServer('s')->command,
        );
    }

    #[Test]
    public function an_undefined_variable_stops_the_load_rather_than_becoming_empty(): void
    {
        $this->expectException(BenchException::class);
        $this->expectExceptionMessageMatches('/\$\{NOPE\} is not defined/');

        $this->load(<<<'YAML'
            mcp:
              s:
                transport: stdio
                command: [php, "${NOPE}/bin/server"]
            YAML);
    }

    #[Test]
    public function a_typo_in_a_key_is_an_error_rather_than_a_silent_default(): void
    {
        $this->expectException(BenchException::class);
        $this->expectExceptionMessageMatches('/unknown key\(s\) in bench\.provisions\.full: mcps/');

        $this->load(<<<'YAML'
            provisions:
              full: {mcps: [s]}
            YAML);
    }

    #[Test]
    public function the_local_overlay_wins_key_by_key_and_replaces_lists(): void
    {
        Fs::write($this->root . '/bench.local.yaml', <<<'YAML'
            vars:
              REPO: /somewhere/else
            run:
              reps: 1
            YAML);

        $config = $this->load(<<<'YAML'
            vars:
              REPO: ${bench_root}/../server
            skills:
              s: {source: "${REPO}/skills"}
            run:
              reps: 5
              timeout: 900
            YAML);

        self::assertSame('/somewhere/else/skills', $config->skillSet('s')->source);
        self::assertSame(1, $config->run->reps);
        // A key the overlay does not mention survives.
        self::assertSame(900, $config->run->timeoutSeconds);
    }

    #[Test]
    public function a_matrix_naming_something_undefined_fails_before_anything_runs(): void
    {
        $this->expectException(BenchException::class);
        $this->expectExceptionMessageMatches('/unknown provision "ghost"/');

        $this->load(<<<'YAML'
            provisions:
              control: {}
            matrix:
              provision: [ghost]
            YAML);
    }

    private function load(string $yaml): \TYPO3\McpBench\Config\BenchConfig
    {
        Fs::write($this->root . '/bench.yaml', $yaml);

        return (new ConfigLoader(Paths::fromRepositoryRoot($this->root)))->load();
    }
}
