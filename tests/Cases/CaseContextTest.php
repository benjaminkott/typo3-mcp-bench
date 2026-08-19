<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Tests\Cases;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TYPO3\McpBench\Cases\BenchCase;
use TYPO3\McpBench\Cases\CaseContext;
use TYPO3\McpBench\Cases\Expectation;
use TYPO3\McpBench\Cases\Script;
use TYPO3\McpBench\Sandbox\ProcessResult;
use TYPO3\McpBench\Target\Target;

final class CaseContextTest extends TestCase
{
    #[Test]
    public function target_facts_are_bound_into_prompt_oracle_and_check(): void
    {
        $bound = CaseContext::fromTarget($this->target())->bind(new BenchCase(
            id: 'example',
            file: 'example.yaml',
            family: 'diagnosis',
            prompt: 'Opening ${site_url}/products returns an error.',
            expect: new Expectation(script: new Script('curl -s ${site_url}/products')),
            oracle: new Script('echo ${site_url}'),
        ));

        self::assertSame('Opening https://bench.ddev.site/products returns an error.', $bound->prompt);
        self::assertSame('curl -s https://bench.ddev.site/products', $bound->expect->script?->shell);
        self::assertSame('echo https://bench.ddev.site', $bound->oracle?->shell);
    }

    #[Test]
    public function an_unknown_placeholder_is_left_alone_rather_than_blanked(): void
    {
        $bound = CaseContext::fromTarget($this->target())->bind(new BenchCase(
            id: 'example',
            file: 'example.yaml',
            family: 'lookup',
            // A TYPO3 prompt is full of things that look like placeholders and
            // are not; blanking them would silently change the question.
            prompt: "What is \$GLOBALS['TYPO3_CONF_VARS']['SYS']['\${unknown_thing}']?",
            expect: new Expectation(contains: ['x']),
        ));

        self::assertStringContainsString('${unknown_thing}', $bound->prompt);
    }

    private function target(): Target
    {
        return new class implements Target {
            public function name(): string
            {
                return 'typo3-13';
            }

            public function workspace(): string
            {
                return '/repo/targets/typo3-13';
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
                return new ProcessResult(0, '', '', 0);
            }

            public function execHost(string $shell, array $env = [], int $timeoutSeconds = 120): ProcessResult
            {
                return new ProcessResult(0, '', '', 0);
            }

            public function describe(): array
            {
                return ['site_url' => 'https://bench.ddev.site', 'typo3_version' => '13.4.34'];
            }
        };
    }
}
