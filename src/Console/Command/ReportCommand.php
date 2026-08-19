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

        if ($input->getOption('pool')) {
            $pool = $this->poolWith($run);
            $summary = $this->bench->aggregator()->pool($pool);
        } else {
            $summary = $this->bench->aggregator()->summarise($run);
            Json::writeFile($run->summaryFile(), $summary);
        }

        if ($input->getOption('json')) {
            $output->writeln(Json::encode($summary, pretty: true));

            return Command::SUCCESS;
        }

        $this->io->title(sprintf('%s%s', $summary['run_id'] ?? 'pooled', $summary['label'] !== '' ? '  ' . $summary['label'] : ''));
        $this->contributors($summary);

        $totals = (array)$summary['totals'];
        $this->io->writeln(sprintf(
            ' %d rows · %d measured · %d void · %d errored · %d awaiting judge · $%.4f',
            (int)$totals['rows'],
            (int)$totals['measured'],
            (int)$totals['void'],
            (int)$totals['errored'],
            (int)$totals['judge_pending'],
            (float)$totals['cost_usd'],
        ));
        $this->io->newLine();

        $this->claimTable($summary);
        $this->perCase($summary);
        $this->toolLedger($summary);
        $this->contextTax($summary);
        $this->voids($summary);

        if (!$input->getOption('pool')) {
            $this->io->writeln(sprintf(' summary: <info>%s</info>', $run->summaryFile()));
        }

        return Command::SUCCESS;
    }

    protected function configure(): void
    {
        $this
            ->addArgument('run', InputArgument::OPTIONAL, 'Run id; defaults to the most recent run')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Emit the full summary as JSON')
            ->addOption('pool', null, InputOption::VALUE_NONE, 'Merge every run that shares this one\'s fingerprint into one table');
    }

    /**
     * Every recorded run that measured the same thing as this one.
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
    private function poolWith(RunHandle $reference): array
    {
        $wanted = Fingerprint::fromManifest($reference->manifest());
        if ($wanted === null) {
            throw new BenchException(sprintf(
                "run %s predates fingerprinting and cannot be pooled.\n"
                . '  Runs recorded before it carry no record of what they measured against.',
                $reference->id,
            ));
        }

        $pool = [];
        $rejected = [];
        foreach ($this->bench->runs()->list() as $candidate) {
            $theirs = Fingerprint::fromManifest($candidate->manifest());
            if ($theirs === null) {
                $rejected[$candidate->id] = 'no fingerprint';
                continue;
            }
            $differences = $wanted->differences($theirs);
            if ($differences === []) {
                $pool[] = $candidate;
                continue;
            }
            $rejected[$candidate->id] = 'differs in ' . implode(', ', $differences);
        }

        foreach ($rejected as $id => $why) {
            $this->io->writeln(sprintf(' <comment>excluded %s — %s</comment>', $id, $why));
        }

        $this->refuseDisagreeingModels($pool);
        $this->refuseDisagreeingSubjects($pool);
        $this->refuseDisagreeingJudges($pool);

        return $pool;
    }

    /**
     * One judge for the whole pool.
     *
     * Unlike a model or a subject, the judge is not an axis anyone is meant to
     * vary — it is the instrument that reads the answers a checker cannot. Two
     * contributors grading the same diagnosis case with a flash model and a
     * frontier one produce a difference in the table that belongs to neither
     * arm, and the arm ids are identical, so nothing else would flag it.
     *
     * @param list<RunHandle> $pool
     */
    private function refuseDisagreeingJudges(array $pool): void
    {
        $seen = [];
        foreach ($pool as $run) {
            $judge = (array)($run->manifest()['judge'] ?? []);
            if ($judge === [] || ($judge['enabled'] ?? true) === false) {
                // A run with nothing judge-graded in it carries no verdict that
                // could disagree, and refusing it would block pooling a sweep of
                // pure lookup cases with anyone at all.
                continue;
            }
            $seen[Fingerprint::digestOf($judge)][] = $run->id;
        }

        if (\count($seen) < 2) {
            return;
        }
        $where = [];
        foreach ($seen as $digest => $runIds) {
            $where[] = sprintf('%s in %s', $digest, implode(', ', $runIds));
        }
        throw new BenchException(sprintf(
            "the pool was graded by more than one judge, so its verdicts are not one measurement:\n  %s\n"
            . '  Agree on `judge.model` before submitting — a judge is the instrument, not an axis.',
            implode("\n  ", $where),
        ));
    }

    /**
     * The same model name must mean the same model everywhere in a pool.
     *
     * An arm id is harness.model.provision.target, so rows merge on the model's
     * *name*. Its reasoning budget is not in that name: `--variant high` for
     * opencode, `--effort` for claude. Two contributors can therefore both
     * submit `deepseek-free` — one thinking hard, one not — and the rows pool
     * into a single arm whose median is over two different experiments.
     *
     * The fingerprint cannot catch this: models are an axis, and contributors
     * are supposed to differ on them. What is not allowed is differing while
     * claiming the same name, and `bench.local.yaml` is deep-merged and not
     * committed, so it is a single uncommitted line away.
     *
     * @param list<RunHandle> $pool
     */
    private function refuseDisagreeingModels(array $pool): void
    {
        $seen = [];
        foreach ($pool as $run) {
            foreach ((array)($run->manifest()['models'] ?? []) as $name => $definition) {
                $identity = Fingerprint::digestOf((array)$definition);
                $seen[(string)$name][$identity][] = $run->id;
            }
        }

        foreach ($seen as $name => $identities) {
            if (\count($identities) < 2) {
                continue;
            }
            $where = [];
            foreach ($identities as $digest => $runIds) {
                $where[] = sprintf('%s in %s', $digest, implode(', ', $runIds));
            }
            throw new BenchException(sprintf(
                "model \"%s\" is defined differently across the pool, so its rows are not one arm:\n  %s\n"
                . '  Reasoning budget lives outside the arm id — check `variant`/`effort` and the model id,'
                . ' and give the two settings two names.',
                $name,
                implode("\n  ", $where),
            ));
        }
    }

    /**
     * The same subject name must mean the same revision everywhere in a pool.
     *
     * The counterpart of the model check, and the more likely mistake: a tool
     * under active development moves weekly, so two people measuring
     * `dev-companion` a fortnight apart are measuring two pieces of software.
     * The arm id carries the name and not the revision, so those rows merge
     * without complaint and the median covers both.
     *
     * Comparing two revisions is a good question — it just needs two names.
     * Declare them as separate subjects with separate refs and they become
     * separate arms, which is what puts them side by side in the table.
     *
     * @param list<RunHandle> $pool
     */
    private function refuseDisagreeingSubjects(array $pool): void
    {
        $seen = [];
        foreach ($pool as $run) {
            foreach ((array)($run->manifest()['subjects'] ?? []) as $name => $definition) {
                $version = (string)(((array)$definition)['version'] ?? '');
                $seen[(string)$name][$version][] = $run->id;
            }
        }

        foreach ($seen as $name => $versions) {
            if (\count($versions) < 2) {
                continue;
            }
            $where = [];
            foreach ($versions as $version => $runIds) {
                $where[] = sprintf('%s in %s', $version === '' ? '(unrecorded)' : $version, implode(', ', $runIds));
            }
            throw new BenchException(sprintf(
                "subject \"%s\" was a different revision in different runs, so its rows are not one arm:\n  %s\n"
                . '  To compare two revisions, declare them as two subjects with two names —'
                . ' that is what makes them two arms in the same table.',
                $name,
                implode("\n  ", $where),
            ));
        }
    }

    /** @param array<string, mixed> $summary */
    private function contributors(array $summary): void
    {
        $pooled = $summary['pooled_from'] ?? null;
        if (!\is_array($pooled) || $pooled === []) {
            return;
        }

        $rows = [];
        foreach ($pooled as $entry) {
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
        foreach ((array)$summary['arms'] as $arm) {
            $delta = $arm['delta_vs_control'] ?? null;
            // A delta whose two halves come from different submissions is still
            // a delta, but it carries a machine and a date along with the
            // provision. Marked rather than hidden, and rather than refused.
            $borrowed = \is_array($delta) && ($delta['across_runs'] ?? false) === true;
            $borrowedControl = $borrowedControl || $borrowed;
            $rows[] = [
                $arm['id']
                    . ($arm['is_control'] ? ' (control)' : '')
                    . ($borrowed ? ' *' : ''),
                sprintf('%d/%d', (int)$arm['passed'], (int)$arm['graded']),
                $this->formatRate($arm['success_rate']),
                $delta === null ? '—' : $this->formatDelta($delta['success_rate'] !== null ? $delta['success_rate'] * 100 : null, '%'),
                $this->formatRate($arm['hallucination_rate']),
                sprintf('$%.4f', (float)$arm['median_cost_usd']),
                $arm['cost_per_success'] === null ? '—' : sprintf('$%.4f', (float)$arm['cost_per_success']),
                (string)(int)$arm['median_input_tokens'],
                (string)(int)$arm['mcp_calls'],
            ];
        }
        $this->io->table(
            ['arm', 'passed', 'success', 'Δ vs control', 'halluc.', 'median cost', 'cost/success', 'median in-tok', 'mcp calls'],
            $rows,
        );

        if ($borrowedControl) {
            $this->io->writeln(
                ' <comment>* measured against a control from another submission — same fingerprint,'
                . " but a different machine and a different day.</comment>\n",
            );
        }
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
                $row[] = $metrics === null
                    ? '—'
                    : sprintf('%d/%d', (int)$metrics['passed'], (int)$metrics['graded']);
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

        $this->io->section('Tool ledger (MCP tools that fired)');
        $rows = [];
        foreach ($tools as $tool) {
            $rows[] = [
                $tool['short_name'],
                (string)$tool['server'],
                (string)$tool['calls'],
                (string)$tool['runs'],
                $this->formatRate($tool['success_rate_when_used']),
                $this->bytes((int)$tool['output_bytes']),
                $this->bytes((int)$tool['mean_output_bytes']),
            ];
        }
        $this->io->table(['tool', 'server', 'calls', 'runs', 'success when used', 'bytes total', 'bytes/call'], $rows);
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

    private function bytes(int $bytes): string
    {
        return $bytes >= 1_000_000
            ? sprintf('%.1fM', $bytes / 1_000_000)
            : ($bytes >= 1000 ? sprintf('%.1fk', $bytes / 1000) : (string)$bytes);
    }
}
