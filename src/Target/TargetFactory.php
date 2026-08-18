<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Target;

use TYPO3\McpBench\Config\Definition;
use TYPO3\McpBench\Config\SubjectConfig;
use TYPO3\McpBench\Config\TargetConfig;
use TYPO3\McpBench\Sandbox\ProcessRunner;
use TYPO3\McpBench\Support\BenchException;
use TYPO3\McpBench\Support\Paths;

/** Resolves a target's `driver:` key to its implementation. */
final readonly class TargetFactory
{
    public function __construct(
        private Paths $paths,
        private ProcessRunner $runner = new ProcessRunner(),
    ) {}

    /** @param list<SubjectConfig> $subjects the tools this target must hold a master for */
    public function create(TargetConfig $config, array $subjects = []): Target
    {
        $options = Definition::of(sprintf('targets.%s.options', $config->name), $config->options);

        return match ($config->driver) {
            'ddev-typo3' => new DdevTypo3Target($config->name, $options, $this->paths, $this->runner, $subjects),
            'directory' => new DirectoryTarget($config->name, $options, $this->paths, $this->runner),
            default => throw new BenchException(sprintf(
                'unknown target driver "%s" for target "%s" — available: ddev-typo3, directory',
                $config->driver,
                $config->name,
            )),
        };
    }
}
