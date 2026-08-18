<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Storage;

use TYPO3\McpBench\Support\Json;

/**
 * What has to be equal before two runs may be compared.
 *
 * Runs are produced on different machines and merged through pull requests, so
 * "the numbers moved" has at least three innocent explanations before it has an
 * interesting one: a colleague's target resolved different dependency versions,
 * a case was reworded, the tool under test moved a commit. Pooling those with
 * yours produces a confident average of two different experiments.
 *
 * So each run carries a fingerprint over exactly the inputs that must match,
 * and nothing else — no timestamps, no paths, no host, no durations. Two runs
 * with the same digest are the same experiment run twice; two with different
 * digests are two experiments, and the parts say which one moved.
 *
 * The parts are the point. A single digest can only ever say "different", which
 * a reviewer cannot act on. `cases` moved is a review of the case diff;
 * `target` moved is a rebuild; `subjects` moved is the thing the benchmark
 * exists to detect.
 *
 * Model and harness are deliberately absent. They are the axes the matrix
 * varies, and contributors are expected to cover different ones — one person
 * has Opus, another has a GPT, another only the free tier. Their rows belong in
 * the same table precisely because they differ there, and they are recorded per
 * row rather than per run. What the fingerprint holds is the ground the axes
 * are measured over.
 *
 * Harness policy is recorded rather than hashed, for the same reason: two
 * harnesses cannot have identical configuration, so a digest over it could
 * never match across contributors. `harness_policy` in the manifest says what
 * each agent could reach, and a reader compares it themselves.
 */
final readonly class Fingerprint
{
    private const ALGORITHM = 'sha256';

    /** @param array<string, string> $parts part name => digest */
    public function __construct(
        public array $parts,
    ) {}

    /**
     * @param array<string, mixed> $manifest
     */
    public static function fromManifest(array $manifest): ?self
    {
        $parts = $manifest['fingerprint']['parts'] ?? null;
        if (!\is_array($parts)) {
            return null;
        }

        /** @var array<string, string> $parts */
        return new self($parts);
    }

    /** @param array<string, mixed> $value */
    public static function digestOf(array $value): string
    {
        return substr(hash(self::ALGORITHM, Json::encode(self::canonical($value))), 0, 16);
    }

    /** The digest of the whole, derived from the parts so the two cannot disagree. */
    public function digest(): string
    {
        return self::digestOf($this->parts);
    }

    /**
     * Which parts differ from another run's, in the order they are worth
     * looking at: an input the benchmark is supposed to hold constant first,
     * the thing under test last.
     *
     * @return list<string>
     */
    public function differences(self $other): array
    {
        $names = array_unique([...array_keys($this->parts), ...array_keys($other->parts)]);
        sort($names);

        $differing = [];
        foreach ($names as $name) {
            if (($this->parts[$name] ?? null) !== ($other->parts[$name] ?? null)) {
                $differing[] = $name;
            }
        }

        return $differing;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'algorithm' => self::ALGORITHM,
            'digest' => $this->digest(),
            'parts' => $this->parts,
        ];
    }

    /**
     * Key order must not change a digest, or the same experiment fingerprints
     * differently depending on which machine serialised it.
     *
     * @param array<array-key, mixed> $value
     *
     * @return array<array-key, mixed>
     */
    private static function canonical(array $value): array
    {
        $isList = array_is_list($value);
        $out = [];
        foreach ($value as $key => $item) {
            $out[$key] = \is_array($item) ? self::canonical($item) : $item;
        }
        if (!$isList) {
            ksort($out);
        }

        return $out;
    }
}
