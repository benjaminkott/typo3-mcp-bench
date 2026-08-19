<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Console\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use TYPO3\McpBench\Config\Arm;
use TYPO3\McpBench\Config\MatrixConfig;
use TYPO3\McpBench\Console\BenchCommand;
use TYPO3\McpBench\Runner\SweepPlan;
use TYPO3\McpBench\Storage\ManifestBuilder;
use TYPO3\McpBench\Support\BenchException;
use TYPO3\McpBench\Support\Json;

/**
 * Runs a measurement sweep and writes a timestamped run directory.
 *
 * The filters narrow the matrix without editing it, which is what makes an
 * exploratory question cheap: `--provision full --case configuration-value
 * --reps 1` is one run, against the same definitions the full sweep uses, so
 * nothing about the setup differs between the quick check and the real thing.
 */
#[AsCommand(name: 'run', description: 'Run a measurement sweep')]
final class RunCommand extends BenchCommand
{
    protected function configure(): void
    {
        $this
            ->addOption('label', 'l', InputOption::VALUE_REQUIRED, 'Label appended to the run directory name', '')
            ->addOption('case', 'c', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Case id, family or tag (repeatable, globs allowed)')
            ->addOption('arm', 'a', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Full arm id (repeatable)')
            ->addOption('harness', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Restrict to these harnesses')
            ->addOption('model', 'm', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Restrict to these models')
            ->addOption('provision', 'p', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Restrict to these provisions')
            ->addOption('target', 't', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Restrict to these targets')
            ->addOption('suite', null, InputOption::VALUE_REQUIRED, 'Named set of cases to ask; defaults to run.suite')
            ->addOption('reps', 'r', InputOption::VALUE_REQUIRED, 'Repetitions per case and arm')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Print the plan and exit')
            ->addOption('skip-preflight', null, InputOption::VALUE_NONE, 'Run even if preflight reports problems')
            ->addOption(
                'no-control',
                null,
                InputOption::VALUE_NONE,
                'Do not add the control arm — only when a baseline with the same fingerprint already exists to pool against',
            );
    }

    protected function handle(InputInterface $input, OutputInterface $output): int
    {
        $config = $this->bench->config();

        // The axis options replace the matrix rather than filtering it, so a
        // one-off question can reach a target or provision the committed matrix
        // leaves out — without editing the file the sweep is defined in.
        $override = new MatrixConfig(
            harnesses: $this->values($input, 'harness'),
            models: $this->values($input, 'model'),
            provisions: $this->values($input, 'provision'),
            targets: $this->values($input, 'target'),
        );

        $arms = $this->bench->matrix()->expand(
            $config,
            $this->values($input, 'arm'),
            $override,
            pairWithControl: !$input->getOption('no-control'),
        );
        $this->warnIfNoControl($arms);

        // `--case` asks a one-off question; `--suite` picks a declared set. The
        // suite is what a submitted result names, so it is recorded either way —
        // a hand-picked selection is not the suite and must not claim to be.
        $suite = $config->suite((string)($input->getOption('suite') ?? '') ?: $config->run->suite);
        $selection = $this->values($input, 'case');
        $cases = $this->bench->cases()->load($selection ?: $suite->cases);
        if ($cases === []) {
            throw new BenchException(sprintf(
                'no cases matched — check --case, or `bench suite:list` for what "%s" selects',
                $suite->name,
            ));
        }

        $reps = $input->getOption('reps') !== null ? (int)$input->getOption('reps') : $config->run->reps;
        $plan = new SweepPlan(
            arms: $arms,
            cases: $cases,
            reps: $reps,
            label: (string)$input->getOption('label'),
            targetConcurrency: $config->run->targetConcurrency,
            suite: $suite->name,
            partial: $selection !== [],
        );

        $this->io->title('Sweep');
        $this->io->definitionList(
            ['arms' => \count($plan->arms)],
            ['cases' => \count($plan->cases)],
            ['reps' => $plan->reps],
            ['runs' => $plan->totalRuns()],
            ['timeout/run' => $config->run->timeoutSeconds . 's'],
        );
        foreach ($plan->arms as $arm) {
            $this->io->writeln(sprintf('  %s%s', $arm->id(), $arm->isControl() ? '   <comment>(control)</comment>' : ''));
        }
        $this->io->newLine();

        $sweep = $this->bench->sweep();
        $problems = $sweep->preflight($plan->arms);
        if ($problems !== []) {
            foreach ($problems as $problem) {
                $this->io->writeln(' <comment>preflight</comment> ' . $problem);
            }
            if (!$input->getOption('skip-preflight')) {
                $this->io->error('preflight failed — fix the above, or pass --skip-preflight to run anyway');

                return Command::FAILURE;
            }
        }

        if ($input->getOption('dry-run')) {
            foreach ($plan->runs() as $planned) {
                $this->io->writeln('  ' . $planned->describe());
            }
            $this->io->note('dry run — nothing was executed');

            return Command::SUCCESS;
        }

        $run = $this->bench->runs()->createRun($plan->label);
        $run->writeManifest((new ManifestBuilder($config, $this->bench->targets(), $this->bench->paths, $this->bench->subjectVersions()))->build($plan, $run));
        $this->io->writeln(sprintf(' run: <info>%s</info>', $run->id));
        $this->io->newLine();

        $started = microtime(true);
        $sweep->execute($plan, $run, function (string $message): void {
            $this->io->writeln($message);
        });

        $summary = $this->bench->aggregator()->summarise($run);
        Json::writeFile($run->summaryFile(), $summary);
        $this->bench->webExporter()->exportIndex();

        $this->io->newLine();
        $this->io->success(sprintf(
            '%d rows in %s — $%.4f total',
            (int)($summary['totals']['rows'] ?? 0),
            $this->duration(microtime(true) - $started),
            (float)($summary['totals']['cost_usd'] ?? 0),
        ));

        $pending = (int)($summary['totals']['judge_pending'] ?? 0);
        if ($pending > 0) {
            $this->io->note(sprintf('%d row(s) await a judge verdict — run `bench judge %s`', $pending, $run->id));
        }
        $this->io->writeln(sprintf(' Next: <info>bench report %s</info>', $run->id));

        return Command::SUCCESS;
    }

    /**
     * Repeatable options also accept comma-separated values, because
     * `-p control,mcp-only` is what everyone types first.
     *
     * @return list<string>
     */
    private function values(InputInterface $input, string $option): array
    {
        $out = [];
        foreach ((array)$input->getOption($option) as $value) {
            foreach (explode(',', (string)$value) as $part) {
                $part = trim($part);
                if ($part !== '') {
                    $out[] = $part;
                }
            }
        }

        return $out;
    }

    /**
     * A sweep without a control arm can report absolute numbers but not the
     * delta that makes them mean anything.
     *
     * @param list<Arm> $arms
     */
    private function warnIfNoControl(array $arms): void
    {
        foreach ($arms as $arm) {
            if ($arm->isControl()) {
                return;
            }
        }

        $this->io->writeln(' <comment>note</comment> no control arm in this selection — results will have no within-run baseline');
    }

    private function duration(float $seconds): string
    {
        return $seconds < 60
            ? sprintf('%.1fs', $seconds)
            : sprintf('%dm %ds', (int)($seconds / 60), (int)fmod($seconds, 60));
    }
}
