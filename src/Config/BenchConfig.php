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
     * @param array<string, SubjectConfig>   $subjects
     * @param array<string, ProvisionConfig> $provisions
     * @param array<string, TargetConfig>    $targets
     * @param array<string, SuiteConfig>     $suites
     */
    public function __construct(
        public array $harnesses,
        public array $models,
        public array $mcpServers,
        public array $skillSets,
        public array $subjects,
        public array $provisions,
        public array $targets,
        public array $suites,
        public MatrixConfig $matrix,
        public RunSettings $run,
        public JudgeSettings $judge,
        public string $sourceFile,
    ) {}

    public function suite(string $name): SuiteConfig
    {
        return $this->suites[$name] ?? throw $this->unknown('suite', $name, array_keys($this->suites));
    }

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

    public function subject(string $name): SubjectConfig
    {
        return $this->subjects[$name] ?? throw $this->unknown('subject', $name, array_keys($this->subjects));
    }

    /**
     * Every subject the matrix can reach, which is what `target:setup` has to
     * prepare a master for. Subjects defined but never provisioned are skipped
     * rather than built: an unused one costs a Composer install and a copy of
     * the workspace.
     *
     * @return list<SubjectConfig>
     */
    public function provisionedSubjects(): array
    {
        $names = [];
        foreach ($this->provisions as $provision) {
            if ($provision->subject !== null) {
                $names[$provision->subject] = true;
            }
        }

        // A subject with nothing to install needs no master: the base the
        // target was built as already is the state where it was never
        // installed. Building one would be a byte-identical copy under a
        // second name.
        return array_values(array_filter(
            array_map($this->subject(...), array_keys($names)),
            static fn (SubjectConfig $s): bool => !$s->isControl(),
        ));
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
