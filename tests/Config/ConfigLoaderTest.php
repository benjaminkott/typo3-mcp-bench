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

    #[Test]
    public function a_subject_becomes_an_arm_without_a_provision_being_written(): void
    {
        $config = $this->load(<<<'YAML'
            subjects:
              some-tool:
                source: {package: vendor/some-tool, version: '^1'}
                install: [bin/install]
                description: A tool
            matrix:
              provision: [control, some-tool]
            YAML);

        // Every provision would otherwise read `subject: <its own name>`, which
        // is configuration carrying no decision.
        self::assertSame('some-tool', $config->provision('some-tool')->subject);
        self::assertSame('A tool', $config->provision('some-tool')->description);
        self::assertTrue($config->provision('control')->isControl());
    }

    #[Test]
    public function a_written_provision_wins_over_the_derived_one(): void
    {
        $config = $this->load(<<<'YAML'
            subjects:
              some-tool:
                source: {package: vendor/some-tool, version: '^1'}
            provisions:
              some-tool:
                description: assembled by hand
            matrix:
              provision: [some-tool]
            YAML);

        self::assertNull($config->provision('some-tool')->subject);
        // A hand-written provision that happens to be empty answers true to
        // isControl(), and must not thereby swallow the control arm.
        self::assertArrayHasKey('control', $config->provisions);
    }

    #[Test]
    public function a_nulled_ref_switches_a_subject_to_a_working_tree(): void
    {
        // How bench.local.yaml replaces a repository source: the merge is deep,
        // so `git:` and `ref:` have to be nulled rather than merely omitted, and
        // a nulled ref is the absence of a ref rather than one written next to
        // no repository.
        $config = $this->load(<<<YAML
            version: 1
            subjects:
              a-tool:
                source:
                  path: /somewhere/checkout
                  git: null
                  ref: null
                install: [bin/install]
            YAML);

        self::assertSame('/somewhere/checkout', $config->subject('a-tool')->path);
        self::assertNull($config->subject('a-tool')->git);
        self::assertNull($config->subject('a-tool')->ref);
    }

    private function load(string $yaml): \TYPO3\McpBench\Config\BenchConfig
    {
        Fs::write($this->root . '/bench.yaml', $yaml);

        return (new ConfigLoader(Paths::fromRepositoryRoot($this->root)))->load();
    }
}
