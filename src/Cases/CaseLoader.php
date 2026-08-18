<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Cases;

use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;
use TYPO3\McpBench\Support\BenchException;
use TYPO3\McpBench\Support\Paths;

/**
 * Finds and parses the case files.
 *
 * Cases live in `cases/<family>/<id>.yaml`; the directory supplies the family
 * and the filename supplies the id unless the file overrides them, so adding a
 * question is one file and no registration step anywhere.
 */
final readonly class CaseLoader
{
    private const KNOWN_KEYS = [
        'id', 'title', 'family', 'tags', 'targets', 'mutates', 'timeout',
        'prompt', 'oracle', 'precondition', 'expect', 'trap', 'notes',
    ];

    public function __construct(
        private Paths $paths,
    ) {}

    /**
     * @param list<string> $patterns glob patterns against the case id; empty = all
     *
     * @return list<BenchCase>
     */
    public function load(array $patterns = []): array
    {
        $dir = $this->paths->cases();
        if (!is_dir($dir)) {
            throw new BenchException(sprintf('no cases directory at %s', $dir));
        }

        $cases = [];
        foreach ($this->files($dir) as $file) {
            $case = $this->parse($file);
            if ($patterns !== [] && !$this->matches($case, $patterns)) {
                continue;
            }
            if (isset($cases[$case->id])) {
                throw new BenchException(sprintf(
                    'duplicate case id "%s" in %s and %s',
                    $case->id,
                    $cases[$case->id]->file,
                    $case->file,
                ));
            }
            $cases[$case->id] = $case;
        }

        ksort($cases);

        return array_values($cases);
    }

    public function parse(string $file): BenchCase
    {
        try {
            $data = Yaml::parseFile($file);
        } catch (ParseException $e) {
            throw new BenchException(sprintf('%s is not valid YAML: %s', $file, $e->getMessage()), previous: $e);
        }
        if (!\is_array($data)) {
            throw new BenchException(sprintf('%s must contain a mapping', $file));
        }

        if (\array_key_exists('setup', $data)) {
            // Renamed rather than kept as an alias: `setup` read like the
            // fixture's seed, which builds the world, where this breaks it for
            // one case. Two things that run at different times and mean
            // opposite things should not share a name.
            throw new BenchException(sprintf(
                '%s: `setup:` is now `precondition:` — it establishes what this one case starts from,'
                . ' which is not what the fixture seed does.',
                $file,
            ));
        }

        $unknown = array_diff(array_keys($data), self::KNOWN_KEYS);
        if ($unknown !== []) {
            throw new BenchException(sprintf(
                '%s: unknown key(s): %s (known: %s)',
                $file,
                implode(', ', $unknown),
                implode(', ', self::KNOWN_KEYS),
            ));
        }

        $id = \is_string($data['id'] ?? null) ? $data['id'] : basename($file, '.yaml');
        $family = \is_string($data['family'] ?? null) ? $data['family'] : basename(\dirname($file));
        $expect = \is_array($data['expect'] ?? null) ? $data['expect'] : [];

        $case = new BenchCase(
            id: $id,
            file: $file,
            family: $family,
            prompt: (string)($data['prompt'] ?? ''),
            expect: Expectation::fromArray($expect, $file),
            title: \is_string($data['title'] ?? null) ? $data['title'] : null,
            tags: array_values(array_map(strval(...), (array)($data['tags'] ?? []))),
            targets: array_values(array_map(strval(...), (array)($data['targets'] ?? []))),
            mutates: (bool)($data['mutates'] ?? false),
            timeoutSeconds: \is_int($data['timeout'] ?? null) ? $data['timeout'] : null,
            oracle: Script::fromValue($data['oracle'] ?? null),
            precondition: Script::fromValue($data['precondition'] ?? null),
            trap: Trap::fromArray(\is_array($data['trap'] ?? null) ? $data['trap'] : null),
            notes: \is_string($data['notes'] ?? null) ? $data['notes'] : null,
        );

        $case->assertValid();

        return $case;
    }

    /**
     * @param list<string> $patterns
     */
    private function matches(BenchCase $case, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if (fnmatch($pattern, $case->id) || fnmatch($pattern, $case->family) || fnmatch($pattern, $case->family . '/' . $case->id)) {
                return true;
            }
            if (\in_array($pattern, $case->tags, true)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private function files(string $dir): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
        );
        /** @var \SplFileInfo $file */
        foreach ($iterator as $file) {
            if ($file->isFile() && \in_array($file->getExtension(), ['yaml', 'yml'], true)) {
                $files[] = $file->getPathname();
            }
        }
        sort($files);

        return $files;
    }
}
