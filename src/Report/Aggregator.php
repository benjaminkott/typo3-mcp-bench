<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Report;

use TYPO3\McpBench\Storage\BaselineStore;
use TYPO3\McpBench\Storage\RunHandle;

/**
 * Turns a ledger into the numbers the benchmark exists to produce.
 *
 * Three views, because three different decisions depend on them. The arm view
 * answers "is this worth installing" — success against cost, with the control
 * arm subtracted so the answer is a delta rather than an absolute. The case
 * view answers "where does it help", which is what tells a maintainer which
 * part of the surface to work on next. The tool ledger answers "what should be
 * cut": a tool that never fires still costs its schema on every request, in
 * every session, forever.
 *
 * Void runs are excluded from every rate and counted separately. A run whose
 * control arm reached an MCP server is not a data point about that arm; folding
 * it in would quietly move the number it was supposed to establish.
 */
final readonly class Aggregator
{
    public function __construct(
        private ?BaselineStore $baselines = null,
    ) {}

    /** @return array<string, mixed> */
    public function summarise(RunHandle $run): array
    {
        $manifest = $run->manifest();

        $summary = [
            'run_id' => $run->id,
            'started_at' => $run->startedAt->format(\DateTimeInterface::ATOM),
            'label' => (string)($manifest['label'] ?? ''),
            'manifest' => $manifest,
            ...$this->build($run->rows()),
        ];

        // The fixed context tax is measured by its own command; when it has
        // run for this sweep, the report carries it next to the benefit so a
        // reader sees both halves of the trade at once.
        $taxFile = $run->directory . '/tax.json';
        if (is_file($taxFile)) {
            $summary['context_tax'] = \TYPO3\McpBench\Support\Json::readFile($taxFile);
        }

        $pinned = $this->baselines?->pinned();
        if ($pinned !== null) {
            $summary['baseline'] = ['run_id' => $pinned['run_id'], 'is_self' => $pinned['run_id'] === $run->id];
        }

        return $summary;
    }

    /**
     * One table from several submissions: the suite's answer.
     *
     * Coverage is expected to be sparse and uneven: contributors have different
     * model access and measure different tools, so one person's rows fill in the
     * Opus column while another's fill in a free tier, and a third submits only
     * ai-mate. Rows group by arm exactly as they do within a single submission,
     * which is why this works at all — the arm id already carries harness,
     * model, provision and target.
     *
     * Callers must have established that the submissions share a fingerprint.
     * Merging across different cases or a different fixture averages two
     * experiments.
     *
     * @param list<RunHandle> $runs
     *
     * @return array<string, mixed>
     */
    public function suite(array $runs): array
    {
        $rows = [];
        $contributors = [];
        foreach ($runs as $run) {
            $rows = [...$rows, ...$run->rows()];
            $manifest = $run->manifest();
            $contributors[] = [
                'run_id' => $run->id,
                'label' => (string)($manifest['label'] ?? ''),
                'started_at' => $run->startedAt->format(\DateTimeInterface::ATOM),
                'host' => $manifest['host']['hostname'] ?? null,
                'harnesses' => $manifest['matrix']['harnesses'] ?? [],
                'models' => $manifest['matrix']['models'] ?? [],
                'provisions' => $manifest['matrix']['provisions'] ?? [],
                'subjects' => array_keys((array)($manifest['subjects'] ?? [])),
            ];
        }

        return [
            'run_id' => null,
            'started_at' => $contributors[0]['started_at'] ?? null,
            'label' => sprintf('%d submission(s)', \count($runs)),
            'submissions' => $contributors,
            'manifest' => $this->mergedManifest($runs),
            ...$this->build($rows),
        ];
    }

    /**
     * One provenance for a suite, not one member's.
     *
     * Taking the newest submission's manifest was wrong in the way that
     * matters: a suite holds several tools by design — that is the whole point
     * of merging — and a panel headed "tools under test" that names one of them
     * describes a table the reader is not looking at.
     *
     * Sections that are *axes* are unioned: subjects, models, harnesses. A name
     * appearing twice with two meanings is exactly what the guard refuses
     * before anything gets here, so the first wins and there is nothing to
     * reconcile. Everything else — the fingerprint, the cases, the target — is
     * equal across submissions by construction, and comes from the most recent
     * one because its own description is the current one.
     *
     * @param list<RunHandle> $runs
     *
     * @return array<string, mixed>
     */
    private function mergedManifest(array $runs): array
    {
        if ($runs === []) {
            return [];
        }

        $manifests = array_map(static fn (RunHandle $run): array => $run->manifest(), $runs);
        usort(
            $manifests,
            static fn (array $a, array $b): int => strcmp((string)($a['started_at'] ?? ''), (string)($b['started_at'] ?? '')),
        );

        $merged = $manifests[array_key_last($manifests)];
        foreach (['subjects', 'models', 'harness_versions', 'harness_policy'] as $section) {
            $union = [];
            foreach ($manifests as $manifest) {
                foreach ((array)($manifest[$section] ?? []) as $name => $value) {
                    $union[$name] ??= $value;
                }
            }
            $merged[$section] = $union;
        }

        // Which machines produced this. Two rows under one arm id recorded on
        // two machines are the strongest evidence an arm reproduces; one host
        // named as though it were the only one hides that there was only one.
        $hosts = [];
        foreach ($manifests as $manifest) {
            $host = $manifest['host']['hostname'] ?? null;
            if (\is_string($host) && !\in_array($host, $hosts, true)) {
                $hosts[] = $host;
            }
        }
        $merged['hosts'] = $hosts;

        return $merged;
    }

    /**
     * @param list<array<string, mixed>> $allRows
     *
     * @return array<string, mixed>
     */
    private function build(array $allRows): array
    {
        $rows = array_values(array_filter($allRows, static fn (array $r): bool => ($r['void'] ?? false) !== true));

        $arms = $this->arms($rows);
        $control = $this->controlArms($arms);
        foreach ($arms as $id => $arm) {
            $reference = $control[$this->controlKey($arm)] ?? null;
            $arms[$id]['delta_vs_control'] = $reference === null || $reference['id'] === $id
                ? null
                : [
                    ...$this->delta($arm, $reference),
                    // True when nothing produced both sides: the comparison
                    // spans submissions rather than sitting inside one.
                    'across_runs' => array_intersect($arm['runs_from'], $reference['runs_from']) === [],
                    'control_from' => $reference['runs_from'],
                ];
        }

        return [
            'totals' => [
                'rows' => \count($allRows),
                'measured' => \count($rows),
                'void' => \count($allRows) - \count($rows),
                'errored' => \count(array_filter($rows, static fn (array $r): bool => ($r['ok'] ?? true) === false)),
                'judge_pending' => \count(array_filter($rows, static fn (array $r): bool => ($r['judge_pending'] ?? false) === true)),
                'cost_usd' => round(Stats::sum(array_map(static fn (array $r): float => (float)($r['cost_usd'] ?? 0), $allRows)), 4),
            ],
            'arms' => array_values($arms),
            'cases' => $this->cases($rows),
            'tools' => $this->tools($rows),
            'void_runs' => array_values(array_map(
                static fn (array $r): array => [
                    'case' => $r['case'] ?? '',
                    'arm' => $r['arm'] ?? '',
                    'rep' => $r['rep'] ?? 0,
                    'reason' => $r['void_reason'] ?? $r['error'] ?? 'unknown',
                ],
                array_filter($allRows, static fn (array $r): bool => ($r['void'] ?? false) === true),
            )),
        ];
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return array<string, array<string, mixed>>
     */
    private function arms(array $rows): array
    {
        $groups = [];
        foreach ($rows as $row) {
            $groups[(string)($row['arm'] ?? '')][] = $row;
        }

        $arms = [];
        foreach ($groups as $id => $armRows) {
            $first = $armRows[0];
            $arms[$id] = [
                'id' => $id,
                'label' => (string)($first['arm_label'] ?? $id),
                'harness' => (string)($first['harness'] ?? ''),
                'model' => (string)($first['model'] ?? ''),
                'model_id' => (string)($first['model_id'] ?? ''),
                'provision' => (string)($first['provision'] ?? ''),
                'target' => (string)($first['target'] ?? ''),
                'is_control' => (bool)($first['is_control'] ?? false),
                'subject' => $first['subject'] ?? null,
                'subject_version' => $first['subject_version'] ?? null,
                // Which submissions these rows came from. In a suite table an arm and
                // its control can come from different submissions, and a delta
                // across that boundary carries a different machine and a
                // different day along with the provision. That is legitimate —
                // a shared baseline is the point of merging — but it has to be
                // visible, or it reads as a within-run comparison.
                'runs_from' => $this->distinctRuns($armRows),
                ...$this->metrics($armRows),
                'families' => $this->byKey($armRows, 'family'),
            ];
        }
        ksort($arms);

        return $arms;
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return list<string>
     */
    private function distinctRuns(array $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            $id = (string)($row['run_id'] ?? '');
            if ($id !== '') {
                $ids[$id] = true;
            }
        }
        ksort($ids);

        return array_keys($ids);
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return array<string, mixed>
     */
    private function metrics(array $rows): array
    {
        $graded = array_values(array_filter($rows, static fn (array $r): bool => $r['passed'] !== null));
        $passed = \count(array_filter($graded, static fn (array $r): bool => $r['passed'] === true));
        $hallucinated = \count(array_filter($rows, static fn (array $r): bool => ($r['hallucinated'] ?? false) === true));
        $costs = array_map(static fn (array $r): float => (float)($r['cost_usd'] ?? 0), $rows);
        $totalCost = Stats::sum($costs);

        return [
            'runs' => \count($rows),
            'graded' => \count($graded),
            'passed' => $passed,
            'success_rate' => Stats::rate($passed, \count($graded)),
            'hallucination_rate' => Stats::rate($hallucinated, \count($rows)),
            'median_cost_usd' => round(Stats::median($costs), 5),
            'total_cost_usd' => round($totalCost, 4),
            // The number that decides whether a cheap arm is actually cheaper:
            // cheap and wrong is not a win.
            'cost_per_success' => $passed === 0 ? null : round($totalCost / $passed, 5),
            'median_turns' => Stats::median(array_map(static fn (array $r): float => (float)($r['turns'] ?? 0), $rows)),
            'median_duration_ms' => Stats::median(array_map(static fn (array $r): float => (float)($r['duration_ms'] ?? 0), $rows)),
            'median_input_tokens' => Stats::median(array_map(static fn (array $r): float => (float)($r['total_input_tokens'] ?? 0), $rows)),
            'median_output_tokens' => Stats::median(array_map(static fn (array $r): float => (float)($r['output_tokens'] ?? 0), $rows)),
            'mcp_calls' => (int)Stats::sum(array_map(static fn (array $r): float => (float)($r['mcp_calls'] ?? 0), $rows)),
            'tool_output_bytes' => (int)Stats::sum(array_map(static fn (array $r): float => (float)($r['tool_output_bytes'] ?? 0), $rows)),
        ];
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return array<string, array<string, mixed>>
     */
    private function byKey(array $rows, string $key): array
    {
        $groups = [];
        foreach ($rows as $row) {
            $groups[(string)($row[$key] ?? '')][] = $row;
        }
        ksort($groups);

        return array_map($this->metrics(...), $groups);
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return list<array<string, mixed>>
     */
    private function cases(array $rows): array
    {
        $groups = [];
        foreach ($rows as $row) {
            $groups[(string)($row['case'] ?? '')][] = $row;
        }
        ksort($groups);

        $cases = [];
        foreach ($groups as $id => $caseRows) {
            $perArm = [];
            foreach ($this->byKeyRows($caseRows, 'arm') as $armId => $armRows) {
                $perArm[$armId] = $this->metrics($armRows);
            }
            $cases[] = [
                'id' => $id,
                'title' => (string)($caseRows[0]['case_title'] ?? $id),
                'family' => (string)($caseRows[0]['family'] ?? ''),
                'tags' => (array)($caseRows[0]['tags'] ?? []),
                'arms' => $perArm,
            ];
        }

        return $cases;
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function byKeyRows(array $rows, string $key): array
    {
        $groups = [];
        foreach ($rows as $row) {
            $groups[(string)($row[$key] ?? '')][] = $row;
        }
        ksort($groups);

        return $groups;
    }

    /**
     * The tuning ledger: per tool, how often it fired, how many bytes it
     * returned, and how the runs that used it fared.
     *
     * @param list<array<string, mixed>> $rows
     *
     * @return list<array<string, mixed>>
     */
    private function tools(array $rows): array
    {
        $tools = [];
        foreach ($rows as $row) {
            $seenInRun = [];
            foreach ((array)($row['tools'] ?? []) as $tool) {
                if (!\is_array($tool)) {
                    continue;
                }
                $name = (string)($tool['name'] ?? '');
                if ($name === '') {
                    continue;
                }
                $tools[$name] ??= [
                    'name' => $name,
                    'short_name' => (string)($tool['short_name'] ?? $name),
                    'server' => $tool['server'] ?? null,
                    'is_mcp' => ($tool['server'] ?? null) !== null,
                    'calls' => 0,
                    'failed_calls' => 0,
                    'output_bytes' => 0,
                    'runs' => 0,
                    'runs_passed' => 0,
                    'arms' => [],
                ];
                ++$tools[$name]['calls'];
                $tools[$name]['output_bytes'] += (int)($tool['output_bytes'] ?? 0);
                if (($tool['failed'] ?? false) === true) {
                    ++$tools[$name]['failed_calls'];
                }
                $arm = (string)($row['arm'] ?? '');
                if (!\in_array($arm, $tools[$name]['arms'], true)) {
                    $tools[$name]['arms'][] = $arm;
                }
                if (!isset($seenInRun[$name])) {
                    $seenInRun[$name] = true;
                    ++$tools[$name]['runs'];
                    if (($row['passed'] ?? null) === true) {
                        ++$tools[$name]['runs_passed'];
                    }
                }
            }
        }

        foreach ($tools as $name => $tool) {
            $tools[$name]['success_rate_when_used'] = Stats::rate($tool['runs_passed'], $tool['runs']);
            $tools[$name]['mean_output_bytes'] = (int)round($tool['output_bytes'] / $tool['calls']);
        }

        uasort($tools, static fn (array $a, array $b): int => $b['calls'] <=> $a['calls']);

        return array_values($tools);
    }

    /**
     * @param array<string, array<string, mixed>> $arms
     *
     * @return array<string, array<string, mixed>>
     */
    private function controlArms(array $arms): array
    {
        $controls = [];
        foreach ($arms as $arm) {
            if ($arm['is_control'] === true) {
                $controls[$this->controlKey($arm)] = $arm;
            }
        }

        return $controls;
    }

    /** @param array<string, mixed> $arm */
    private function controlKey(array $arm): string
    {
        // Same harness, same model, same target — so the delta isolates the
        // provision instead of mixing in a model change.
        return sprintf('%s|%s|%s', $arm['harness'], $arm['model'], $arm['target']);
    }

    /**
     * @param array<string, mixed> $arm
     * @param array<string, mixed> $control
     *
     * @return array<string, mixed>
     */
    private function delta(array $arm, array $control): array
    {
        $diff = static function (?float $a, ?float $b): ?float {
            return $a === null || $b === null ? null : round($a - $b, 5);
        };

        return [
            'control_arm' => $control['id'],
            'success_rate' => $diff($arm['success_rate'], $control['success_rate']),
            'hallucination_rate' => $diff($arm['hallucination_rate'], $control['hallucination_rate']),
            'median_cost_usd' => $diff((float)$arm['median_cost_usd'], (float)$control['median_cost_usd']),
            'median_turns' => $diff((float)$arm['median_turns'], (float)$control['median_turns']),
            'median_input_tokens' => $diff((float)$arm['median_input_tokens'], (float)$control['median_input_tokens']),
            'median_duration_ms' => $diff((float)$arm['median_duration_ms'], (float)$control['median_duration_ms']),
        ];
    }
}
