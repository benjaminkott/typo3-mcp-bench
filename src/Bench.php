<?php

declare(strict_types=1);

namespace TYPO3\McpBench;

use TYPO3\McpBench\Cases\CaseLoader;
use TYPO3\McpBench\Config\BenchConfig;
use TYPO3\McpBench\Config\ConfigLoader;
use TYPO3\McpBench\Config\MatrixExpander;
use TYPO3\McpBench\Grading\DeterministicGrader;
use TYPO3\McpBench\Grading\JudgeRunner;
use TYPO3\McpBench\Harness\AdapterRegistry;
use TYPO3\McpBench\Mcp\McpProbe;
use TYPO3\McpBench\Provision\Provisioner;
use TYPO3\McpBench\Report\Aggregator;
use TYPO3\McpBench\Report\WebExporter;
use TYPO3\McpBench\Runner\Sweep;
use TYPO3\McpBench\Storage\BaselineStore;
use TYPO3\McpBench\Storage\RunStore;
use TYPO3\McpBench\Support\Paths;
use TYPO3\McpBench\Config\SubjectCheckouts;
use TYPO3\McpBench\Config\SubjectVersions;
use TYPO3\McpBench\Target\TargetFactory;

/**
 * Wiring, in one place.
 *
 * A benchmark this size does not need a dependency injection container, but it
 * does need the graph to be written down once rather than reassembled in every
 * command. Configuration is loaded lazily, so commands that do not need it —
 * `doctor` on a fresh checkout, `cases validate` — still work when bench.yaml
 * is missing or broken.
 */
final class Bench
{
    private ?BenchConfig $config = null;
    private ?SubjectVersions $subjectVersions = null;

    public function __construct(
        public readonly Paths $paths,
        private readonly ?string $configFile = null,
    ) {}

    public static function create(?string $root = null, ?string $configFile = null): self
    {
        return new self(Paths::fromRepositoryRoot($root), $configFile);
    }

    public function config(): BenchConfig
    {
        return $this->config ??= (new ConfigLoader($this->paths))->load($this->configFile);
    }

    public function cases(): CaseLoader
    {
        return new CaseLoader($this->paths);
    }

    public function adapters(): AdapterRegistry
    {
        return new AdapterRegistry();
    }

    public function subjectCheckouts(): SubjectCheckouts
    {
        return new SubjectCheckouts($this->paths);
    }

    /** Shared, so the manifest and every ledger row report the same revision. */
    public function subjectVersions(): SubjectVersions
    {
        return $this->subjectVersions ??= new SubjectVersions($this->paths);
    }

    public function targets(): TargetFactory
    {
        return new TargetFactory($this->paths);
    }

    public function matrix(): MatrixExpander
    {
        return new MatrixExpander();
    }

    public function provisioner(): Provisioner
    {
        return new Provisioner($this->config());
    }

    public function sweep(): Sweep
    {
        return new Sweep(
            config: $this->config(),
            subjectVersions: $this->subjectVersions(),
            paths: $this->paths,
            adapters: $this->adapters(),
            targetFactory: $this->targets(),
            provisioner: $this->provisioner(),
            grader: new DeterministicGrader(),
        );
    }

    public function judge(): JudgeRunner
    {
        return new JudgeRunner($this->config(), $this->paths, $this->adapters());
    }

    public function runs(): RunStore
    {
        return new RunStore($this->paths);
    }

    public function baselines(): BaselineStore
    {
        return new BaselineStore($this->paths, $this->runs());
    }

    public function aggregator(): Aggregator
    {
        return new Aggregator($this->baselines());
    }

    public function webExporter(): WebExporter
    {
        return new WebExporter($this->paths, $this->runs(), $this->baselines(), $this->aggregator());
    }

    public function mcpProbe(): McpProbe
    {
        return new McpProbe();
    }
}
