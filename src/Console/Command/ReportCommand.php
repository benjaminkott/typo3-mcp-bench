<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Console\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use TYPO3\McpBench\Console\BenchCommand;
use TYPO3\McpBench\Report\SuiteGuard;
use TYPO3\McpBench\Support\BenchException;
use TYPO3\McpBench\Storage\Fingerprint;
use TYPO3\McpBench\Storage\RunHandle;
use TYPO3\McpBench\Support\Json;

/**
 * The three tables the benchmark exists to produce.
 *
 * The claim table says whether a provision is worth installing, with the
 * control arm subtracted so the answer is a delta. The tool ledger says which
 * tools earn their place. The tuning list says which never fired at all — and
 * a tool that never fires still costs its schema on every request of every
 * session, which is what makes that list actionable rather than trivia.
 */
#[AsCommand(name: 'report', description: 'Report a run: claim table, per-case deltas and the tool ledger')]
final class ReportCommand extends BenchCommand
{
    protected function handle(InputInterface $input, OutputInterface $output): int
    {
        $runs = $this->bench->runs();
        $runId = $input->getArgument('run');
        $run = $runId !== null ? $runs->find((string)$runId) : $runs->latest();
        if ($run === null) {
            throw new BenchException($runId !== null ? sprintf('no run "%s"', $runId) : 'no runs recorded yet — start one with `bench run`');
        }

        if ($input->getOption('suite')) {
            $submissions = $this->submissionsFor($run);
            $summary = $this->bench->aggregator()->suite($submissions);
        } else {
            $summary = $this->bench->aggregator()->summarise($run);
            Json::writeFile($run->summaryFile(), $summary);
        }

        if ($input->getOption('json')) {
            $output->writeln(Json::encode($summary, pretty: true));

            return Command::SUCCESS;
        }

        $this->io->title(sprintf(
            '%s%s',
            // A submission is named by its id; a suite by its name, falling
            // back to the digest for results recorded before suites were named.
            $summary['run_id'] ?? sprintf(
                'suite %s',
                (string)(($summary['manifest']['suite']['name'] ?? null)
                    ?? ($summary['manifest']['fingerprint']['digest'] ?? 'unknown')),
            ),
            $summary['label'] !== '' ? '  ' . $summary['label'] : '',
        ));
        $this->contributors($summary);

        $totals = (array)$summary['totals'];
        $this->io->writeln(sprintf(
            ' %d rows · %d measured · %d void · %d errored · %d awaiting judge · %d ungraded · $%.4f',
            (int)$totals['rows'],
            (int)$totals['measured'],
            (int)$totals['void'],
            (int)$totals['errored'],
            (int)$totals['judge_pending'],
            // Questions that carry no verdict, whether or not a row exists.
            // Everything to the left of this is counted from rows that exist,
            // so a sweep that stopped early reads as complete unless the gap is
            // stated.
            (int)($totals['ungraded'] ?? 0),
            (float)$totals['cost_usd'],
        ));
        $this->io->newLine();

        $this->claimTable($summary);
        $this->perCase($summary);
        $this->toolLedger($summary);
        $this->skillLedger($summary);
        $this->contextTax($summary);
        $this->voids($summary);

        if (!$input->getOption('suite')) {
            $this->io->writeln(sprintf(' summary: <info>%s</info>', $run->summaryFile()));
        }

        return Command::SUCCESS;
    }

    protected function configure(): void
    {
        $this
            ->addArgument('run', InputArgument::OPTIONAL, 'Run id; defaults to the most recent run')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Emit the full summary as JSON')
            ->addOption('suite', null, InputOption::VALUE_NONE, 'Report the whole suite: every submission that shares this run\'s fingerprint, merged');
    }

    /**
     * Every submission that answered the same suite as this one.
     *
     * Comparability is decided by the fingerprint rather than by the label or
     * the date, because the failure being prevented is silent: a colleague's
     * target that resolved different dependency versions, or a case reworded
     * since, produces rows that merge without complaint and average two
     * different experiments.
     *
     * Runs that differ are named along with the part that differs, because
     * "not comparable" is not something a reviewer can act on and "your cases
     * digest differs" is.
     *
     * @return list<RunHandle>
     */
    private function submissionsFor(RunHandle $reference): array
    {
        $wanted = Fingerprint::fromManifest($reference->manifest());
        if ($wanted === null) {
            throw new BenchException(sprintf(
                "run %s predates fingerprinting, so the suite it belongs to is unknown.\n"
                . '  Runs recorded before it carry no record of what they measured against.',
                $reference->id,
            ));
        }

        $submissions = [];
        $rejected = [];
        foreach ($this->bench->runs()->list() as $candidate) {
            $theirs = Fingerprint::fromManifest($candidate->manifest());
            if ($theirs === null) {
                $rejected[$candidate->id] = 'no fingerprint';
                continue;
            }
            $differences = $wanted->differences($theirs);
            if ($differences === []) {
                $submissions[] = $candidate;
                continue;
            }
            $rejected[$candidate->id] = 'differs in ' . implode(', ', $differences);
        }

        foreach ($rejected as $id => $why) {
            $this->io->writeln(sprintf(' <comment>excluded %s — %s</comment>', $id, $why));
        }

        $problems = (new SuiteGuard())->problems($submissions);
        if ($problems !== []) {
            // Refused rather than reported: a table this command cannot defend
            // must not be printed at all. The web export takes the same list and
            // shows it beside each suite instead, because a reviewer needs to
            // see which suite is broken and why.
            throw new BenchException(implode("\n\n", $problems));
        }

        return $submissions;
    }

    /** @param array<string, mixed> $summary */
    private function contributors(array $summary): void
    {
        $submissions = $summary['submissions'] ?? null;
        if (!\is_array($submissions) || $submissions === []) {
            return;
        }

        $rows = [];
        foreach ($submissions as $entry) {
            $entry = (array)$entry;
            $rows[] = [
                (string)$entry['run_id'],
                (string)($entry['host'] ?? '—'),
                implode(', ', (array)$entry['harnesses']),
                implode(', ', (array)$entry['models']),
                implode(', ', (array)$entry['provisions']),
            ];
        }
        $this->io->table(['run', 'host', 'harness', 'model', 'provision'], $rows);
    }

    /** @param array<string, mixed> $summary */
    private function claimTable(array $summary): void
    {
        $this->io->section('Claim table');
        $rows = [];
        $borrowedControl = false;
        $incomplete = [];
        foreach ((array)$summary['arms'] as $arm) {
            $delta = $arm['delta_vs_control'] ?? null;
            // A delta whose two halves come from different submissions is still
            // a delta, but it carries a machine and a date along with the
            // provision. Marked rather than hidden, and rather than refused.
            $borrowed = \is_array($delta) && ($delta['across_runs'] ?? false) === true;
            $borrowedControl = $borrowedControl || $borrowed;
            if (($arm['complete'] ?? true) === false) {
                // The two shortfalls named apart, because they are answered
                // by different commands — and because an arm that answered
                // every question and is waiting on the judge has not fallen
                // short of anything the agent was asked to do.
                $incomplete[] = sprintf(
                    '%s — %d answered and awaiting a verdict, %d not run',
                    (string)$arm['id'],
                    (int)$arm['cases_pending'],
                    (int)$arm['cases_missing'],
                );
            }
            $rows[] = [
                $arm['id']
                    . ($arm['is_control'] ? ' (control)' : '')
                    . ($borrowed ? ' *' : ''),
                // How much of the suite the rate beside it stands on. Without
                // it a row holding one verdict of seventeen questions is
                // indistinguishable from a clean sweep.
                sprintf(
                    '%d/%d%s',
                    (int)$arm['cases_graded'],
                    (int)$arm['cases_expected'],
                    ($arm['complete'] ?? true) === false ? ' !' : '',
                ),
                sprintf('%d/%d', (int)$arm['passed'], (int)$arm['graded']),
                $this->formatRate($arm['success_rate']),
                $this->formatArmDelta($arm),
                $this->formatRate($arm['hallucination_rate']),
                sprintf('$%.2f', (float)$arm['total_cost_usd']),
                sprintf('$%.4f', (float)$arm['median_cost_usd']),
                $arm['cost_per_success'] === null ? '—' : sprintf('$%.4f', (float)$arm['cost_per_success']),
                sprintf('%d', (int)$arm['total_turns']),
                $this->duration((float)$arm['total_duration_ms']),
                $this->tokens((int)$arm['total_context_tokens']),
                sprintf(
                    '%s/%s',
                    $this->tokens((int)$arm['total_input_tokens']),
                    $this->tokens((int)$arm['total_output_tokens']),
                ),
                (string)(int)$arm['mcp_calls'],
            ];
        }
        $this->io->table(
            // Each header names its unit: "cost" alone is three different
            // numbers, and a reader guessing which one is reading a number they
            // cannot use.
            // Totals for what a run spends, because the question is what asking
            // one arm the whole suite cost. `context` is what entered the
            // conversation once each; `billed in` re-reads the whole prefix
            // every turn and so tracks turn count more than reading.
            ['arm', 'verdicts', 'passed', 'success', 'Δ vs control', 'halluc.', '$ total', '$/case', '$/pass', 'turns', 'time', 'context', 'billed in/out', 'mcp'],
            $rows,
        );

        if ($incomplete !== []) {
            // Said out loud rather than left to the reader to notice, because
            // the shape of the mistake is quiet: nothing in a success rate
            // shows that most of the suite is missing from it.
            $this->io->writeln(sprintf(
                " <comment>! holds a verdict on less of the suite than was asked, so the success rate
"
                . "   beside it is a progress report and not a result:</comment>
   %s
",
                implode("
   ", $incomplete),
            ));
        }

        if ($borrowedControl) {
            $this->io->writeln(
                ' <comment>* measured against a control from another submission — same fingerprint,'
                . " but a different machine and a different day.</comment>\n",
            );
        }
    }

    /**
     * The delta cell, with the number of questions it is made of.
     *
     * A delta is taken over the cases both arms hold a verdict on, so on an incomplete
     * table it is not the difference between the two rates printed beside it.
     * The count is what stops that reading as an inconsistency, and it is also
     * the figure that says whether the delta is worth anything: two points over
     * seventeen cases is a finding, two points over one is a coin toss.
     *
     * @param array<string, mixed> $arm
     */
    private function formatArmDelta(array $arm): string
    {
        $delta = $arm['delta_vs_control'] ?? null;
        if (!\is_array($delta)) {
            return '—';
        }

        $shared = (int)($delta['shared_cases'] ?? 0);
        if ($shared === 0) {
            return 'no shared case';
        }

        $formatted = $this->formatDelta($delta['success_rate'] !== null ? $delta['success_rate'] * 100 : null, '%');

        return $shared < (int)$arm['cases_expected'] ? sprintf('%s (of %d)', $formatted, $shared) : $formatted;
    }

    /** @param array<string, mixed> $summary */
    private function perCase(array $summary): void
    {
        $armIds = array_map(static fn (array $a): string => (string)$a['id'], (array)$summary['arms']);
        if ($armIds === []) {
            return;
        }

        $this->io->section('Per case');
        $rows = [];
        foreach ((array)$summary['cases'] as $case) {
            $row = [$case['id'], $case['family']];
            foreach ($armIds as $armId) {
                $metrics = $case['arms'][$armId] ?? null;
                // The pass count and what it took, together. A tool that turns
                // one failing case into a passing one while tripling the time
                // on five others shows as a win in the aggregate and as what it
                // is here.
                $row[] = $metrics === null
                    ? '—'
                    : sprintf(
                        '%d/%d  %dt %s',
                        (int)$metrics['passed'],
                        (int)$metrics['graded'],
                        (int)($metrics['median_turns'] ?? 0),
                        $this->duration((float)($metrics['median_duration_ms'] ?? 0)),
                    );
            }
            $rows[] = $row;
        }
        $this->io->table(['case', 'family', ...array_map($this->shortArm(...), $armIds)], $rows);
    }

    /** @param array<string, mixed> $summary */
    private function toolLedger(array $summary): void
    {
        $tools = array_values(array_filter((array)$summary['tools'], static fn (array $t): bool => $t['is_mcp'] === true));
        if ($tools === []) {
            return;
        }

        // One table per server. A suite report can hold several packages at
        // once, and a flat list would put one server's tools beside another's
        // under a single "success when used" column — a number that only means
        // something within the arms that had the tool available.
        $byServer = [];
        foreach ($tools as $tool) {
            $byServer[(string)($tool['server'] ?? 'unnamed server')][] = $tool;
        }

        foreach ($byServer as $server => $serverTools) {
            $this->io->section(sprintf('Tools that fired — %s', $server));
            $rows = [];
            foreach ($serverTools as $tool) {
                $rows[] = [
                    $tool['short_name'],
                    (string)$tool['calls'],
                    (string)$tool['runs'],
                    (string)\count((array)$tool['arms']),
                    $this->formatRate($tool['success_rate_when_used']),
                    $this->tokens((int)$tool['context_tokens']),
                    $this->tokens((int)$tool['mean_context_tokens']),
                ];
            }
            // Context, not bytes. Bytes are what crossed the wire; tokens are
            // what the call cost the run, and for anything that reaches the
            // context by another route the two say opposite things.
            $this->io->table(['tool', 'calls', 'runs', 'arms', 'success when used', 'context total', 'per call'], $rows);
        }
    }

    /**
     * The skills that were actually loaded.
     *
     * Its own table rather than a section of the tool ledger, because the two
     * answer to different servers and one "success when used" column across
     * both would compare arms that never had the same things available.
     *
     * @param array<string, mixed> $summary
     */
    private function skillLedger(array $summary): void
    {
        $skills = array_values(array_filter(
            (array)$summary['tools'],
            static fn (array $t): bool => ($t['is_skill'] ?? false) === true,
        ));
        if ($skills === []) {
            return;
        }

        $this->io->section('Skills that fired');
        $rows = [];
        foreach ($skills as $skill) {
            $rows[] = [
                $skill['short_name'],
                (string)$skill['calls'],
                (string)$skill['runs'],
                (string)\count((array)$skill['arms']),
                $this->formatRate($skill['success_rate_when_used']),
                $this->tokens((int)$skill['context_tokens']),
                $this->tokens((int)$skill['mean_context_tokens']),
            ];
        }
        $this->io->table(['skill', 'calls', 'runs', 'arms', 'success when used', 'context total', 'per call'], $rows);
    }

    /** @param array<string, mixed> $summary */
    private function contextTax(array $summary): void
    {
        $tax = $summary['context_tax'] ?? null;
        if (!\is_array($tax) || !isset($tax['measurements'])) {
            $this->io->writeln(' <comment>no context tax measured for this run</comment> — run <info>bench tax</info> to add it');
            $this->io->newLine();

            return;
        }

        $this->io->section('Context tax (paid on every request, used or not)');
        $rows = [];
        foreach ((array)$tax['measurements'] as $measurement) {
            $rows[] = [
                (string)$measurement['arm'],
                (string)(int)$measurement['baseline_tokens'],
                (string)(int)$measurement['provisioned_tokens'],
                sprintf('+%d', (int)$measurement['tax_tokens']),
            ];
        }
        $this->io->table(['arm', 'without', 'with', 'tax'], $rows);
    }

    /** @param array<string, mixed> $summary */
    private function voids(array $summary): void
    {
        $voids = (array)($summary['void_runs'] ?? []);
        if ($voids === []) {
            return;
        }
        $this->io->section('Void runs (excluded from every rate above)');
        foreach ($voids as $void) {
            $this->io->writeln(sprintf('  %s / %s rep %s — %s', $void['case'], $void['arm'], $void['rep'], $void['reason']));
        }
        $this->io->newLine();
    }

    private function shortArm(string $armId): string
    {
        $parts = explode('.', $armId);

        return \count($parts) >= 3 ? $parts[2] . '/' . $parts[1] : $armId;
    }

    /**
     * Latency is the other price, and it was measured from the first run
     * without ever being shown. A tool that leaves success unchanged and
     * doubles the time it takes has not broken even.
     */
    private function duration(float $ms): string
    {
        if ($ms < 1000) {
            return sprintf('%d ms', (int)round($ms));
        }
        $seconds = $ms / 1000;

        return $seconds < 60
            ? sprintf('%.1f s', $seconds)
            : sprintf('%dm %02ds', (int)($seconds / 60), (int)round(fmod($seconds, 60)));
    }

    /**
     * Both halves of what a request costs in context.
     *
     * Input is what the provisioning and the conversation carry; output is what
     * the model wrote. A tool that adds fifty thousand tokens of schema and one
     * that makes the model answer at three times the length are different
     * problems with the same bill, and one number cannot tell them apart.
     */
    /** Millions get their own step: a suite total runs to seven figures, and "6666.1k" is four digits to divide before it reads. */
    private function tokens(int $count): string
    {
        if ($count >= 1_000_000) {
            return sprintf('%.1fM', $count / 1_000_000);
        }

        return $count >= 1000 ? sprintf('%.1fk', $count / 1000) : (string)$count;
    }
}
