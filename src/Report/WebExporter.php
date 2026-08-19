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
 * Suite results are exported alongside, one per fingerprint, and they are the
 * answer the benchmark is actually for. A run is one person's matrix on one
 * afternoon; the question is what the suite says once everyone's rows are in,
 * and nobody can produce that on their own — one contributor has Opus access,
 * another measures a different tool. Merging them is arithmetic the browser
 * must not do, because a median of medians is not a median, so the suite table
 * is computed here by the same code `bench report --suite` prints.
 */
final readonly class WebExporter
{
    public function __construct(
        private Paths $paths,
        private RunStore $runs,
        private BaselineStore $baselines,
        private Aggregator $aggregator = new Aggregator(),
        private SuiteGuard $guard = new SuiteGuard(),
    ) {}

    /** @return array{runs: int, file: string} */
    public function exportIndex(bool $rebuildSummaries = false): array
    {
        $entries = [];

        foreach ($this->runs->list() as $run) {
            if ($rebuildSummaries || $this->isStale($run)) {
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
                        // Carried into the list so a run whose sweep stopped
                        // early cannot present a rate over three cases as its
                        // headline number.
                        'cases_graded' => $arm['cases_graded'],
                        'cases_expected' => $arm['cases_expected'],
                        'complete' => $arm['complete'],
                    ],
                    (array)($summary['arms'] ?? []),
                ),
                'mcp_servers' => (array)($manifest['mcp_servers'] ?? []),
                // Carried into the index so the run list can say which of these
                // rows belong to which suite, without opening each summary.
                // Null for a run recorded before fingerprints existed, which is
                // not the same fact as a fingerprint that disagrees.
                'fingerprint' => $manifest['fingerprint'] ?? null,
                'suite' => $manifest['suite'] ?? null,
                'summary_url' => sprintf('%s/summary.json', $run->id),
            ];
        }

        $index = [
            'generated_at' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format(\DateTimeInterface::ATOM),
            'baseline' => $this->baselines->pinned(),
            'suites' => $this->exportSuites(),
            'runs' => $entries,
        ];

        $file = $this->paths->runs() . '/index.json';
        Json::writeFile($file, $index);

        return ['runs' => \count($entries), 'file' => $file];
    }

    /**
     * Whether a run's stored summary has to be computed again.
     *
     * A ledger is final once written, so a summary would never need rebuilding
     * if the arithmetic over it never changed. It does change — a number gets a
     * denominator it was missing — and a summary written by the older code is
     * then not a cache of this one. Reading it produces a page with fields
     * missing rather than an error.
     */
    private function isStale(RunHandle $run): bool
    {
        if (!is_file($run->summaryFile())) {
            return true;
        }

        return (int)(Json::readFile($run->summaryFile())['schema'] ?? 0) !== Aggregator::SCHEMA;
    }

    /**
     * One suite result per fingerprint.
     *
     * A suite whose submissions cannot be merged is still listed, with the
     * reason. Leaving it out would hide the thing a reviewer has to act on: two
     * submissions that agree on cases, fixture and target, and disagree about
     * what a model name or a subject name means.
     *
     * Submissions recorded before fingerprinting are left out entirely — not
     * gathered into a group of their own either, because "we do not know what
     * these measured against" is not something they have in common.
     *
     * @return list<array<string, mixed>>
     */
    private function exportSuites(): array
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

        $suites = [];
        foreach ($groups as $digest => $group) {
            /** @var list<RunHandle> $members */
            $members = $group['runs'];
            $problems = $this->guard->problems($members);
            $file = sprintf('suite-%s.json', $digest);

            if ($problems === []) {
                Json::writeFile($this->paths->runs() . '/' . $file, $this->aggregator->suite($members));
            }

            $newest = $members[array_key_last($members)]->manifest();

            $suites[] = [
                'digest' => $digest,
                'name' => $newest['suite']['name'] ?? null,
                // A digest is an identity, not a description. What a reader is
                // choosing between is "full, 18 cases on typo3-14" and "smoke,
                // one case", so the row carries both. The name comes from the
                // newest submission because that is the one whose config is
                // current; the digest beside it is what actually decides.
                'targets' => array_values((array)($newest['matrix']['targets'] ?? [])),
                'case_count' => \count((array)($newest['cases'] ?? [])),
                'parts' => $group['fingerprint']->parts,
                'run_ids' => array_map(static fn (RunHandle $run): string => $run->id, $members),
                'problems' => $problems,
                'summary_url' => $problems === [] ? $file : null,
            ];
        }

        // Most-covered first: the suite with the most submissions behind it is
        // the one a reader wants, and the others are usually its history.
        usort($suites, static fn (array $a, array $b): int => \count($b['run_ids']) <=> \count($a['run_ids']));

        return $suites;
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
