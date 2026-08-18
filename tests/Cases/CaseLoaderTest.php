<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Tests\Cases;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TYPO3\McpBench\Cases\CaseLoader;
use TYPO3\McpBench\Support\BenchException;
use TYPO3\McpBench\Support\Fs;
use TYPO3\McpBench\Support\Paths;

final class CaseLoaderTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/mcp-bench-cases-' . bin2hex(random_bytes(4));
        Fs::ensureDirectory($this->root . '/cases/lookup');
    }

    protected function tearDown(): void
    {
        Fs::remove($this->root);
    }

    #[Test]
    public function the_directory_supplies_the_family_and_the_filename_the_id(): void
    {
        $this->writeCase('lookup/trusted-hosts.yaml', <<<'YAML'
            prompt: What is the effective trustedHostsPattern?
            expect:
              contains: [".*"]
            YAML);

        $cases = $this->load();

        self::assertCount(1, $cases);
        self::assertSame('trusted-hosts', $cases[0]->id);
        self::assertSame('lookup', $cases[0]->family);
    }

    #[Test]
    public function a_case_with_no_expectation_is_refused(): void
    {
        $this->writeCase('lookup/ungraded.yaml', "prompt: anything\n");

        $this->expectException(BenchException::class);
        $this->expectExceptionMessageMatches('/defines no expectation/');
        $this->load();
    }

    #[Test]
    public function two_cases_claiming_one_id_is_an_error_rather_than_a_silent_win(): void
    {
        $this->writeCase('lookup/a.yaml', "id: same\nprompt: p\nexpect: {contains: [x]}\n");
        Fs::ensureDirectory($this->root . '/cases/diagnosis');
        $this->writeCase('diagnosis/b.yaml', "id: same\nprompt: p\nexpect: {contains: [x]}\n");

        $this->expectException(BenchException::class);
        $this->expectExceptionMessageMatches('/duplicate case id "same"/');
        $this->load();
    }

    #[Test]
    public function an_invalid_regex_is_caught_at_load_time_not_at_grading_time(): void
    {
        $this->writeCase('lookup/bad-regex.yaml', "prompt: p\nexpect: {matches: ['/unterminated']}\n");

        $this->expectException(BenchException::class);
        $this->expectExceptionMessageMatches('/invalid pattern/');
        $this->load();
    }

    #[Test]
    public function filters_match_id_family_and_tag(): void
    {
        $this->writeCase('lookup/one.yaml', "prompt: p\ntags: [runtime-state]\nexpect: {contains: [x]}\n");
        $this->writeCase('lookup/two.yaml', "prompt: p\nexpect: {contains: [x]}\n");

        self::assertCount(2, $this->load(['lookup']));
        self::assertCount(1, $this->load(['one']));
        self::assertCount(1, $this->load(['runtime-state']));
        self::assertCount(2, $this->load(['*o*']));
    }

    /**
     * @param list<string> $patterns
     *
     * @return list<\TYPO3\McpBench\Cases\BenchCase>
     */
    private function load(array $patterns = []): array
    {
        return (new CaseLoader(Paths::fromRepositoryRoot($this->root)))->load($patterns);
    }

    private function writeCase(string $relative, string $yaml): void
    {
        Fs::write($this->root . '/cases/' . $relative, $yaml);
    }
}
