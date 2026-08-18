<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Config;

use TYPO3\McpBench\Support\BenchException;

/**
 * The whole experiment in one object: what can be run, and what should be.
 *
 * Everything is looked up by name and every lookup failure names the section
 * and the alternatives, because a matrix referring to a provision that does not
 * exist should stop the sweep before it spends money, not halfway through it.
 */
final readonly class BenchConfig
{
    /**
     * @param array<string, HarnessConfig>   $harnesses
     * @param array<string, ModelConfig>     $models
     * @param array<string, McpServerConfig> $mcpServers
     * @param array<string, SkillSetConfig>  $skillSets
     * @param array<string, ProvisionConfig> $provisions
     * @param array<string, TargetConfig>    $targets
     */
    public function __construct(
        public array $harnesses,
        public array $models,
        public array $mcpServers,
        public array $skillSets,
        public array $provisions,
        public array $targets,
        public MatrixConfig $matrix,
        public RunSettings $run,
        public JudgeSettings $judge,
        public string $sourceFile,
    ) {}

    public function harness(string $name): HarnessConfig
    {
        return $this->harnesses[$name] ?? throw $this->unknown('harness', $name, array_keys($this->harnesses));
    }

    public function model(string $name): ModelConfig
    {
        return $this->models[$name] ?? throw $this->unknown('model', $name, array_keys($this->models));
    }

    public function mcpServer(string $name): McpServerConfig
    {
        return $this->mcpServers[$name] ?? throw $this->unknown('mcp', $name, array_keys($this->mcpServers));
    }

    public function skillSet(string $name): SkillSetConfig
    {
        return $this->skillSets[$name] ?? throw $this->unknown('skills', $name, array_keys($this->skillSets));
    }

    public function provision(string $name): ProvisionConfig
    {
        return $this->provisions[$name] ?? throw $this->unknown('provision', $name, array_keys($this->provisions));
    }

    public function target(string $name): TargetConfig
    {
        return $this->targets[$name] ?? throw $this->unknown('target', $name, array_keys($this->targets));
    }

    /** @param list<string> $known */
    private function unknown(string $section, string $name, array $known): BenchException
    {
        return new BenchException(sprintf(
            'unknown %s "%s" — %s defines: %s',
            $section,
            $name,
            basename($this->sourceFile),
            $known === [] ? '(none)' : implode(', ', $known),
        ));
    }
}
