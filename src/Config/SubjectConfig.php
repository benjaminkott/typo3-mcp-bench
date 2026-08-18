<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Config;

use TYPO3\McpBench\Support\BenchException;

/**
 * A tool under test: where its code comes from, and how it is switched on.
 *
 * What a tool *provides* is deliberately not declared here. We do not know it
 * in advance, it changes with every release, and a hand-maintained list of a
 * package's skills or servers stops measuring the package and starts measuring
 * the transcription. So a subject states only two things — how to get it into
 * the target, and which command turns it on — and the benchmark observes the
 * rest by diffing the workspace against the master it was copied from.
 *
 * The two halves run at different times, and the seam matters:
 *
 *   - `source` and `require` are Composer work. They happen once, at
 *     `target:setup`, and the result is recorded as that subject's master.
 *   - `install` writes agent configuration and depends on which harness the arm
 *     runs, so it happens per run, after the reset, with `${harness}` bound.
 *
 * That split is what keeps a reset at a fifth of a second while still letting
 * the control arm start from a workspace where the subject was never installed.
 */
final readonly class SubjectConfig
{
    /**
     * @param string|null   $path       local checkout: mounted into the target and added as a Composer path repository
     * @param string|null   $package    Composer package name, for a subject that is published
     * @param list<string>  $require    explicit constraints; derived from `path`/`package` when empty
     * @param list<string>  $install    argv run inside the target per arm; `${harness}` is bound to the arm's harness
     * @param array<string, string> $installEnv
     * @param list<string>  $artefacts  paths that must exist after `install`, relative to the workspace
     */
    public function __construct(
        public string $name,
        public ?string $path = null,
        public ?string $package = null,
        public string $version = '*',
        public bool $dev = false,
        public array $require = [],
        public array $install = [],
        public array $installEnv = [],
        public array $artefacts = [],
        public ?string $versionRef = null,
        public ?string $description = null,
    ) {}

    public static function fromDefinition(string $name, Definition $def): self
    {
        $def->rejectUnknownKeys(['source', 'require', 'install', 'install_env', 'artefacts', 'version_ref', 'description']);

        $source = $def->child('source');
        $source->rejectUnknownKeys(['path', 'package', 'version', 'dev']);

        $path = $source->stringOrNull('path');
        $package = $source->stringOrNull('package');

        if ($path === null && $package === null) {
            throw new BenchException(sprintf(
                'subject "%s": source needs either `path:` (a checkout) or `package:` (a published package).',
                $name,
            ));
        }
        if ($path !== null && $package !== null) {
            throw new BenchException(sprintf(
                'subject "%s": source names both `path:` and `package:`. A subject has one origin,'
                . ' or a run cannot say which of the two it measured.',
                $name,
            ));
        }

        return new self(
            name: $name,
            path: $path,
            package: $package,
            version: $source->string('version', $path !== null ? '*@dev' : '*'),
            dev: $source->bool('dev', false),
            require: $def->stringList('require'),
            install: $def->stringList('install'),
            installEnv: $def->stringMap('install_env'),
            artefacts: $def->stringList('artefacts'),
            // Defaults to the checkout, so a local subject stamps its commit
            // into every manifest without having to say so twice.
            versionRef: $def->stringOrNull('version_ref') ?? $path,
            description: $def->stringOrNull('description'),
        );
    }

    /** Where DDEV mounts the checkout, so the container can see a path repository. */
    public function mountPoint(): string
    {
        return '/var/www/subject-' . $this->name;
    }

    /**
     * The Composer constraints that put this subject into the target.
     *
     * Derived rather than declared wherever possible: for a checkout the
     * package name is in its own composer.json, and repeating it in bench.yaml
     * is one more thing that can drift out of agreement with the code.
     *
     * @return list<string>
     */
    public function requirements(): array
    {
        if ($this->require !== []) {
            return $this->require;
        }
        if ($this->package !== null) {
            return [$this->package . ':' . $this->version];
        }

        return [$this->packageNameFromCheckout() . ':' . $this->version];
    }

    /** The Composer repository this subject needs, or null when it comes from Packagist. */
    public function pathRepository(): ?string
    {
        return $this->path !== null ? $this->mountPoint() : null;
    }

    private function packageNameFromCheckout(): string
    {
        $manifest = rtrim((string)$this->path, '/') . '/composer.json';
        if (!is_file($manifest)) {
            throw new BenchException(sprintf(
                "subject \"%s\": no composer.json at %s\n"
                . '  Point `source.path` at the package checkout, or name the constraint in `require:`.',
                $this->name,
                $manifest,
            ));
        }

        $name = json_decode((string)file_get_contents($manifest), true)['name'] ?? null;
        if (!\is_string($name) || $name === '') {
            throw new BenchException(sprintf(
                'subject "%s": %s declares no package name.',
                $this->name,
                $manifest,
            ));
        }

        return $name;
    }
}
