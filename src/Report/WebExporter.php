<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Report;

use TYPO3\McpBench\Storage\BaselineStore;
use TYPO3\McpBench\Storage\Fingerprint;
use TYPO3\McpBench\Storage\RunHandle;
use TYPO3\McpBench\Storage\RunStore;
use TYPO3\McpBench\Support\Json;
use TYPO3\McpBench\Support\Paths;

/**
 * Writes the index the web app loads first.
 *
 * The app is a static page over static files: `runs/index.json` lists every run
 * with the handful of headline numbers a time series needs, and each run's own
 * `summary.json` carries the detail a drilldown asks for. No server, no
 * database, nothing to keep running — which is what lets a run directory be
 * committed, copied to a colleague, or opened two years later and still render.
 *
 * Pools are exported alongside, one per fingerprint, and they are the answer
 * the benchmark is actually for. A run is one person's matrix on one afternoon;
 * the question is what the suite says once everyone's rows are in, and nobody
 * can produce that on their own — one contributor has Opus access, another
 * measures a different tool. Merging them is arithmetic the browser must not
 * do, because a median of medians is not a median, so the pooled table is
 * computed here by the same code `bench report --pool` prints.
 */
final readonly class WebExporter
{
    public function __construct(
        private Paths $paths,
        private RunStore $runs,
        private BaselineStore $baselines,
        private Aggregator $aggregator = new Aggregator(),
        private PoolGuard $guard = new PoolGuard(),
    ) {}

    /** @return array{runs: int, file: string} */
    public function exportIndex(bool $rebuildSummaries = false): array
    {
        $entries = [];

        foreach ($this->runs->list() as $run) {
            if ($rebuildSummaries || !is_file($run->summaryFile())) {
                Json::writeFile($run->summaryFile(), $this->aggregator->summarise($run));
            }
            $summary = Json::readFile($run->summaryFile());
            $manifest = $run->manifest();

            $entries[] = [
                'run_id' => $run->id,
                'started_at' => $summary['started_at'] ?? $run->startedAt->format(\DateTimeInterface::ATOM),
                'label' => $summary['label'] ?? '',
                'totals' => $summary['totals'] ?? [],
                'harnesses' => $this->distinct($summary, 'harness'),
                'models' => $this->distinct($summary, 'model'),
                'provisions' => $this->distinct($summary, 'provision'),
                'targets' => $this->distinct($summary, 'target'),
                'case_count' => \count((array)($summary['cases'] ?? [])),
                'arms' => array_map(
                    static fn (array $arm): array => [
                        'id' => $arm['id'],
                        'label' => $arm['label'],
                        'harness' => $arm['harness'],
                        'model' => $arm['model'],
                        'provision' => $arm['provision'],
                        'target' => $arm['target'],
                        'is_control' => $arm['is_control'],
                        'success_rate' => $arm['success_rate'],
                        'hallucination_rate' => $arm['hallucination_rate'],
                        'median_cost_usd' => $arm['median_cost_usd'],
                        'cost_per_success' => $arm['cost_per_success'],
                        'median_input_tokens' => $arm['median_input_tokens'],
                        'runs' => $arm['runs'],
                    ],
                    (array)($summary['arms'] ?? []),
                ),
                'mcp_servers' => (array)($manifest['mcp_servers'] ?? []),
                // Carried into the index so the run list can say which of these
                // rows may be pooled with which, without opening each summary.
                // Null for a run recorded before fingerprints existed, which is
                // not the same fact as a fingerprint that disagrees.
                'fingerprint' => $manifest['fingerprint'] ?? null,
                'summary_url' => sprintf('%s/summary.json', $run->id),
            ];
        }

        $index = [
            'generated_at' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format(\DateTimeInterface::ATOM),
            'baseline' => $this->baselines->pinned(),
            'pools' => $this->exportPools(),
            'runs' => $entries,
        ];

        $file = $this->paths->runs() . '/index.json';
        Json::writeFile($file, $index);

        return ['runs' => \count($entries), 'file' => $file];
    }

    /**
     * One pooled table per fingerprint.
     *
     * A pool that cannot be merged is still listed, with the reason. Leaving it
     * out would hide the thing a reviewer has to act on: two submissions that
     * look poolable, agree on cases and fixture, and disagree about what a
     * model name or a subject name means.
     *
     * Runs recorded before fingerprinting are not pooled at all — not as a
     * group of their own either, because "we do not know what these measured
     * against" is not something they have in common.
     *
     * @return list<array<string, mixed>>
     */
    private function exportPools(): array
    {
        $groups = [];
        foreach ($this->runs->list() as $run) {
            $fingerprint = Fingerprint::fromManifest($run->manifest());
            if ($fingerprint === null) {
                continue;
            }
            $groups[$fingerprint->digest()] ??= ['fingerprint' => $fingerprint, 'runs' => []];
            $groups[$fingerprint->digest()]['runs'][] = $run;
        }

        $pools = [];
        foreach ($groups as $digest => $group) {
            /** @var list<RunHandle> $members */
            $members = $group['runs'];
            $problems = $this->guard->problems($members);
            $file = sprintf('pool-%s.json', $digest);

            if ($problems === []) {
                Json::writeFile($this->paths->runs() . '/' . $file, $this->aggregator->pool($members));
            }

            $newest = $members[array_key_last($members)]->manifest();

            $pools[] = [
                'digest' => $digest,
                // A digest identifies a pool but does not describe it. What a
                // reader is choosing between is "the 18-case suite on typo3-14"
                // and "the one-case shakedown", so the row says that too.
                'targets' => array_values((array)($newest['matrix']['targets'] ?? [])),
                'case_count' => \count((array)($newest['cases'] ?? [])),
                'parts' => $group['fingerprint']->parts,
                'run_ids' => array_map(static fn (RunHandle $run): string => $run->id, $members),
                'problems' => $problems,
                'summary_url' => $problems === [] ? $file : null,
            ];
        }

        // Most-covered first: the pool with the most runs behind it is the one
        // a reader wants, and the others are usually its history.
        usort($pools, static fn (array $a, array $b): int => \count($b['run_ids']) <=> \count($a['run_ids']));

        return $pools;
    }

    /**
     * @param array<string, mixed> $summary
     *
     * @return list<string>
     */
    private function distinct(array $summary, string $key): array
    {
        $values = [];
        foreach ((array)($summary['arms'] ?? []) as $arm) {
            if (\is_array($arm) && \is_string($arm[$key] ?? null)) {
                $values[$arm[$key]] = true;
            }
        }

        return array_keys($values);
    }
}
