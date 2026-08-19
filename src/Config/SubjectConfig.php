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
     * @param string|null   $git        repository cloned into var/checkouts and then used as a checkout
     * @param string|null   $ref        branch, tag or commit to check out; the default branch when absent
     * @param string|null   $package    Composer package name, for a subject that is published
     * @param list<string>  $require    explicit constraints; derived from `path`/`package` when empty
     * @param list<string>  $install    argv run inside the target per arm; `${harness}` is bound to the arm's harness
     * @param array<string, string> $installEnv
     * @param list<string>  $artefacts  paths that must exist after `install`, relative to the workspace
     */
    public function __construct(
        public string $name,
        public ?string $path = null,
        public ?string $git = null,
        public ?string $ref = null,
        public ?string $package = null,
        public string $version = '*',
        public bool $dev = false,
        public array $require = [],
        public array $install = [],
        public array $installEnv = [],
        public array $artefacts = [],
        public ?string $versionRef = null,
        public ?string $description = null,
        public bool $control = false,
    ) {}

    public static function fromDefinition(string $name, Definition $def): self
    {
        $def->rejectUnknownKeys(['source', 'control', 'require', 'install', 'install_env', 'artefacts', 'version_ref', 'description']);

        $source = $def->child('source');
        $source->rejectUnknownKeys(['path', 'git', 'ref', 'package', 'version', 'dev']);

        $path = $source->stringOrNull('path');
        $git = $source->stringOrNull('git');
        $package = $source->stringOrNull('package');

        $origins = array_filter(['path' => $path, 'git' => $git, 'package' => $package]);
        if (\count($origins) > 1) {
            throw new BenchException(sprintf(
                'subject "%s": source names %s. A subject has one origin, or a run cannot say'
                . ' which of them it measured.',
                $name,
                implode(' and ', array_keys($origins)),
            ));
        }
        // The resolved value, not the key. A local override replaces a source by
        // nulling the keys it does not want — deep merge leaves everything it
        // does not mention in place — and a `ref: null` written to switch a
        // subject to a working tree is the absence of a ref, not a ref.
        $ref = $source->stringOrNull('ref');
        if ($git === null && $ref !== null) {
            throw new BenchException(sprintf('subject "%s": `ref:` only means something next to `git:`.', $name));
        }

        // `control: true` says outright what an empty source would otherwise
        // only imply. Both spellings are accepted and they must agree: a
        // subject with something to install is not the arm defined by having
        // nothing, whatever it calls itself.
        $control = $def->bool('control', $origins === []);

        if ($control && $origins !== []) {
            throw new BenchException(sprintf(
                'subject "%s" is marked `control: true` but has a source to install.'
                . ' The control is the arm with nothing installed; an arm that installs a package'
                . ' and leaves it unconfigured is a different thing and needs a different name.',
                $name,
            ));
        }
        if (!$control && $origins === []) {
            throw new BenchException(sprintf(
                'subject "%s" has no `source:`. Give it `path:` or `package:`,'
                . ' or mark it `control: true` if it is meant to install nothing.',
                $name,
            ));
        }
        if ($control && $def->stringList('install') !== []) {
            throw new BenchException(sprintf(
                'subject "%s" is the control but carries an `install:` command. There is nothing to install.',
                $name,
            ));
        }
        return new self(
            name: $name,
            path: $path,
            git: $git,
            ref: $ref,
            package: $package,
            // A checkout — declared or cloned — is required as a dev version,
            // because a working tree carries no release tag. `$path` is still
            // empty for a `git:` subject at this point: the loader fills it in
            // once it knows where the clone will live.
            version: $source->string('version', $path !== null || $git !== null ? '*@dev' : '*'),
            dev: $source->bool('dev', false),
            require: $def->stringList('require'),
            install: $def->stringList('install'),
            installEnv: $def->stringMap('install_env'),
            artefacts: $def->stringList('artefacts'),
            // Defaults to the checkout, so a local subject stamps its commit
            // into every manifest without having to say so twice.
            versionRef: $def->stringOrNull('version_ref') ?? $path,
            description: $def->stringOrNull('description'),
            control: $control,
        );
    }

    /**
     * The subject with nothing to install: the arm every other one is measured
     * against.
     *
     * Declared with `control: true`, and inferred from an absent source when
     * that is left out. The two are checked against each other at load time, so
     * there is no way to end up with a subject whose flag and whose source
     * disagree about what it is.
     *
     * It needs no master of its own: the base the target was built as already
     * is the state where nothing was installed.
     */
    public function isControl(): bool
    {
        return $this->control;
    }

    /**
     * A repository is a checkout that does not exist yet.
     *
     * `git:` resolves to `path:` — cloned into var/checkouts, checked out at
     * `ref`, then mounted and required exactly as a hand-cloned one would be.
     * Everything downstream stays one code path, and the commit lands in the
     * manifest the same way.
     *
     * The two spellings answer different questions. `path:` measures the
     * working tree in front of you, which is what you want while developing the
     * thing. `git:` measures a named commit, which is what a result submitted
     * to someone else has to be able to claim — a colleague cannot reproduce a
     * number that came from a directory on your machine.
     */
    public function needsCheckout(): bool
    {
        return $this->git !== null;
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
