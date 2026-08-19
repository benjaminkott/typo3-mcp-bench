<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Report;

use TYPO3\McpBench\Storage\BaselineStore;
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
 */
final readonly class WebExporter
{
    public function __construct(
        private Paths $paths,
        private RunStore $runs,
        private BaselineStore $baselines,
        private Aggregator $aggregator = new Aggregator(),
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
            'runs' => $entries,
        ];

        $file = $this->paths->runs() . '/index.json';
        Json::writeFile($file, $index);

        return ['runs' => \count($entries), 'file' => $file];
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
