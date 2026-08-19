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
    /**
     * The shape of a summary, bumped whenever a field is added or its meaning
     * changes.
     *
     * A summary is a cache of arithmetic over a ledger that never changes, so
     * it is written once and read for years — including by a page that expects
     * fields this version did not produce. A stale cache then shows blanks
     * where the coverage of a rate should be, which is the failure the coverage
     * fields exist to prevent.
     */
    public const SCHEMA = 3;

    public function __construct(
        private ?BaselineStore $baselines = null,
    ) {}

    /** @return array<string, mixed> */
    public function summarise(RunHandle $run): array
    {
        $manifest = $run->manifest();

        $summary = [
            'schema' => self::SCHEMA,
            'run_id' => $run->id,
            'started_at' => $run->startedAt->format(\DateTimeInterface::ATOM),
            'label' => (string)($manifest['label'] ?? ''),
            'manifest' => $manifest,
            ...$this->build($run->rows(), $manifest),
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

        $manifest = $this->mergedManifest($runs);

        return [
            'schema' => self::SCHEMA,
            'run_id' => null,
            'started_at' => $contributors[0]['started_at'] ?? null,
            'label' => sprintf('%d submission(s)', \count($runs)),
            'submissions' => $contributors,
            'manifest' => $manifest,
            ...$this->build($rows, $manifest),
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
     * @param array<string, mixed>       $manifest
     *
     * @return array<string, mixed>
     */
    private function build(array $allRows, array $manifest = []): array
    {
        $rows = array_values(array_filter($allRows, static fn (array $r): bool => ($r['void'] ?? false) !== true));

        $groups = [];
        foreach ($rows as $row) {
            $groups[(string)($row['arm'] ?? '')][] = $row;
        }
        ksort($groups);

        $arms = $this->arms($groups, $this->expectedCases($manifest, $allRows));
        $control = $this->controlArms($arms);
        foreach ($arms as $id => $arm) {
            $reference = $control[$this->controlKey($arm)] ?? null;
            $arms[$id]['delta_vs_control'] = $reference === null || $reference['id'] === $id
                ? null
                : $this->delta($groups[$id], $groups[(string)$reference['id']]);
        }

        return [
            'totals' => [
                'rows' => \count($allRows),
                'measured' => \count($rows),
                'void' => \count($allRows) - \count($rows),
                'errored' => \count(array_filter($rows, static fn (array $r): bool => ($r['ok'] ?? true) === false)),
                'judge_pending' => \count(array_filter($rows, static fn (array $r): bool => ($r['judge_pending'] ?? false) === true)),
                // Questions that were asked and carry no verdict, summed over
                // the arms. A success rate cannot show this — its denominator
                // is what came back — so the count sits beside it, or nothing
                // on the page says the table is reading half a sweep.
                //
                // Ungraded rather than unanswered: most of these were answered,
                // and are waiting on the judge rather than on the agent.
                'ungraded' => array_sum(array_map(
                    static fn (array $a): int => $a['cases_pending'] + $a['cases_missing'],
                    $arms,
                )),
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
     * @param array<string, list<array<string, mixed>>> $groups   arm id => its measured rows
     * @param array<string, list<string>>               $expected target => the cases it was asked
     *
     * @return array<string, array<string, mixed>>
     */
    private function arms(array $groups, array $expected): array
    {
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
                ...$this->coverage($armRows, $expected[(string)($first['target'] ?? '')] ?? []),
                'families' => $this->byKey($armRows, 'family'),
            ];
        }
        ksort($arms);

        return $arms;
    }

    /**
     * Which questions an arm was asked, and which of them it holds a verdict on.
     *
     * The success rate divides by the verdicts that came back, which is the
     * only honest denominator for a rate — but on its own it says nothing about
     * how much of the suite is behind it. An arm holding one verdict of
     * seventeen questions reads as a perfect score, and a reader comparing it
     * to a control with seventeen is comparing two different exams.
     *
     * The two ways a question ends up without a verdict are kept apart because
     * they are fixed differently, and because they are not the same shortfall:
     * `pending` was answered and is waiting on the judge, `missing` was never
     * put to the agent or could not be measured. Neither is a failure of the
     * thing under test, and neither may be folded into a rate.
     *
     * @param list<array<string, mixed>> $rows
     * @param list<string>               $expected
     *
     * @return array<string, mixed>
     */
    private function coverage(array $rows, array $expected): array
    {
        $graded = $this->gradedCases($rows);
        $attempted = [];
        foreach ($rows as $row) {
            $attempted[(string)($row['case'] ?? '')] = true;
        }

        $pending = [];
        $missing = [];
        foreach ($expected as $case) {
            if (\in_array($case, $graded, true)) {
                continue;
            }
            if (isset($attempted[$case])) {
                $pending[] = $case;
                continue;
            }
            $missing[] = $case;
        }

        return [
            'cases_expected' => \count($expected),
            'cases_graded' => \count($graded),
            'cases_pending' => \count($pending),
            'cases_missing' => \count($missing),
            'pending_cases' => $pending,
            'missing_cases' => $missing,
            'coverage' => Stats::rate(\count($graded), \count($expected)),
            // The flag the tables key off: a rate from an incomplete arm is a
            // progress report, not a result, and must not be read as one.
            'complete' => $pending === [] && $missing === [],
        ];
    }

    /**
     * The cases an arm holds a verdict on, in order.
     *
     * @param list<array<string, mixed>> $rows
     *
     * @return list<string>
     */
    private function gradedCases(array $rows): array
    {
        $cases = [];
        foreach ($rows as $row) {
            if (($row['passed'] ?? null) === null) {
                continue;
            }
            $cases[(string)($row['case'] ?? '')] = true;
        }
        ksort($cases);

        return array_keys($cases);
    }

    /**
     * What each target's arms were asked, by target.
     *
     * The manifest is the authority: it lists every case in the suite, and
     * since a case names the targets it applies to, a question that was never
     * put to this target is not counted against an arm that did not answer it.
     *
     * A manifest written before cases carried their targets cannot support that
     * distinction, and assuming every case applies everywhere would report a
     * complete run as short by whatever it was right to skip. There the rows
     * themselves are the evidence: every case some arm on that target was
     * asked. That understates a case no arm reached, and never overstates one.
     *
     * @param array<string, mixed>       $manifest
     * @param list<array<string, mixed>> $allRows
     *
     * @return array<string, list<string>>
     */
    private function expectedCases(array $manifest, array $allRows): array
    {
        $cases = array_map(static fn ($case): array => (array)$case, (array)($manifest['cases'] ?? []));
        $targetAware = false;
        foreach ($cases as $case) {
            $targetAware = $targetAware || \array_key_exists('targets', $case);
        }

        $byTarget = [];
        foreach ($allRows as $row) {
            $target = (string)($row['target'] ?? '');
            $byTarget[$target] ??= [];
            // Void rows count as asked: the question was put, and the answer
            // could not be measured. Dropping it here would make an arm that
            // voided half the suite look like it covered all of the rest.
            $byTarget[$target][(string)($row['case'] ?? '')] = true;
        }

        if ($targetAware) {
            foreach ($byTarget as $target => $seen) {
                foreach ($cases as $case) {
                    $id = (string)($case['id'] ?? '');
                    $targets = array_map(static fn ($t): string => (string)$t, (array)($case['targets'] ?? []));
                    if ($id === '' || ($targets !== [] && !\in_array($target, $targets, true))) {
                        continue;
                    }
                    $seen[$id] = true;
                }
                $byTarget[$target] = $seen;
            }
        }

        $expected = [];
        foreach ($byTarget as $target => $seen) {
            ksort($seen);
            $expected[$target] = array_keys($seen);
        }

        return $expected;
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
            // Totals beside the medians, because the two answer different
            // questions and the claim table asks the first: what did asking
            // this arm the whole suite cost. A median describes one typical
            // case and hides an arm that is ordinary sixteen times and
            // catastrophic once. Comparable only across arms that answered the
            // same questions, which is what the verdicts column is there to
            // show.
            'total_turns' => (int)Stats::sum(array_map(static fn (array $r): float => (float)($r['turns'] ?? 0), $rows)),
            'total_duration_ms' => (int)Stats::sum(array_map(static fn (array $r): float => (float)($r['duration_ms'] ?? 0), $rows)),
            'total_context_tokens' => (int)Stats::sum(array_map(static fn (array $r): float => (float)($r['context_tokens'] ?? 0), $rows)),
            'total_input_tokens' => (int)Stats::sum(array_map(static fn (array $r): float => (float)($r['total_input_tokens'] ?? 0), $rows)),
            'total_output_tokens' => (int)Stats::sum(array_map(static fn (array $r): float => (float)($r['output_tokens'] ?? 0), $rows)),
            // What the work actually put into the context, as against
            // `median_input_tokens`, which is the billed sum and re-counts the
            // whole prefix once per turn — it tracks how many turns an arm took
            // far more closely than what it read.
            'median_context_tokens' => Stats::median(array_map(static fn (array $r): float => (float)($r['context_tokens'] ?? 0), $rows)),
            'median_input_tokens' => Stats::median(array_map(static fn (array $r): float => (float)($r['total_input_tokens'] ?? 0), $rows)),
            'median_output_tokens' => Stats::median(array_map(static fn (array $r): float => (float)($r['output_tokens'] ?? 0), $rows)),
            'mcp_calls' => (int)Stats::sum(array_map(static fn (array $r): float => (float)($r['mcp_calls'] ?? 0), $rows)),
            // Reported even when it is zero, unlike the per-run log line. Zero
            // skills loaded across a whole suite by a package that ships twelve
            // is the finding, and a figure that vanishes when it is zero cannot
            // state it.
            'skill_calls' => (int)Stats::sum(array_map(static fn (array $r): float => (float)($r['skill_calls'] ?? 0), $rows)),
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
                $skill = \is_string($tool['skill'] ?? null) ? (string)$tool['skill'] : null;
                // A harness runs every skill through one generic tool, so the
                // tool's name alone would pool a package's whole skill set into
                // a single row and report it as one thing that fired often.
                $key = $skill !== null ? $name . '#' . $skill : $name;
                $tools[$key] ??= [
                    'name' => $name,
                    'short_name' => (string)($tool['short_name'] ?? $name),
                    'server' => $tool['server'] ?? null,
                    'skill' => $skill,
                    'is_mcp' => ($tool['server'] ?? null) !== null,
                    'is_skill' => $skill !== null,
                    'calls' => 0,
                    'failed_calls' => 0,
                    'output_bytes' => 0,
                    'context_tokens' => 0,
                    'runs' => 0,
                    'runs_passed' => 0,
                    'arms' => [],
                ];
                ++$tools[$key]['calls'];
                $tools[$key]['output_bytes'] += (int)($tool['output_bytes'] ?? 0);
                $tools[$key]['context_tokens'] += (int)($tool['context_tokens'] ?? 0);
                if (($tool['failed'] ?? false) === true) {
                    ++$tools[$key]['failed_calls'];
                }
                $arm = (string)($row['arm'] ?? '');
                if (!\in_array($arm, $tools[$key]['arms'], true)) {
                    $tools[$key]['arms'][] = $arm;
                }
                if (!isset($seenInRun[$key])) {
                    $seenInRun[$key] = true;
                    ++$tools[$key]['runs'];
                    if (($row['passed'] ?? null) === true) {
                        ++$tools[$key]['runs_passed'];
                    }
                }
            }
        }

        foreach ($tools as $key => $tool) {
            $tools[$key]['success_rate_when_used'] = Stats::rate($tool['runs_passed'], $tool['runs']);
            $tools[$key]['mean_output_bytes'] = (int)round($tool['output_bytes'] / $tool['calls']);
            $tools[$key]['mean_context_tokens'] = (int)round($tool['context_tokens'] / $tool['calls']);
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
     * The difference between an arm and its control, over the questions both of
     * them answered.
     *
     * Not the difference between the two headline rates. Those are taken over
     * whatever each arm holds a verdict on, and subtracting one from the other
     * when the two sets differ is not a comparison at all: an arm with a single
     * verdict on an easy case beats a control with seventeen, by eight points,
     * out of nothing. Restricting both sides to the same cases
     * makes the number a comparison again, and `shared_cases` says how much it
     * rests on — one case is a delta the same way a coin toss is a rate.
     *
     * Cost, turns and duration are restricted for the same reason. A median
     * over one lookup against a median over seventeen mixed cases measures
     * which questions were asked, not what the provision did to them.
     *
     * @param list<array<string, mixed>> $armRows
     * @param list<array<string, mixed>> $controlRows
     *
     * @return array<string, mixed>
     */
    private function delta(array $armRows, array $controlRows): array
    {
        $shared = array_values(array_intersect($this->gradedCases($armRows), $this->gradedCases($controlRows)));
        $mine = $this->onlyCases($armRows, $shared);
        $theirs = $this->onlyCases($controlRows, $shared);

        $arm = $shared === [] ? null : $this->metrics($mine);
        $control = $shared === [] ? null : $this->metrics($theirs);

        $diff = static function (string $key) use ($arm, $control): ?float {
            if ($arm === null || $control === null || $arm[$key] === null || $control[$key] === null) {
                return null;
            }

            return round((float)$arm[$key] - (float)$control[$key], 5);
        };

        return [
            'control_arm' => (string)$controlRows[0]['arm'],
            // How many questions the comparison is made of. Zero means the two
            // arms have no graded question in common, and every figure below
            // is null rather than a difference of two unrelated numbers.
            'shared_cases' => \count($shared),
            'success_rate' => $diff('success_rate'),
            'hallucination_rate' => $diff('hallucination_rate'),
            'median_cost_usd' => $diff('median_cost_usd'),
            'median_turns' => $diff('median_turns'),
            'median_context_tokens' => $diff('median_context_tokens'),
            'median_input_tokens' => $diff('median_input_tokens'),
            'median_duration_ms' => $diff('median_duration_ms'),
            // True when nothing produced both sides: the comparison spans
            // submissions rather than sitting inside one. Taken over the rows
            // the delta is actually made of, not over everything the two arms
            // ever recorded.
            'across_runs' => array_intersect($this->distinctRuns($mine), $this->distinctRuns($theirs)) === [],
            'control_from' => $this->distinctRuns($theirs),
        ];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param list<string>               $cases
     *
     * @return list<array<string, mixed>>
     */
    private function onlyCases(array $rows, array $cases): array
    {
        return array_values(array_filter(
            $rows,
            static fn (array $row): bool => \in_array((string)($row['case'] ?? ''), $cases, true),
        ));
    }
}
