<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Console\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use TYPO3\McpBench\Config\Arm;
use TYPO3\McpBench\Console\BenchCommand;
use TYPO3\McpBench\Harness\AgentRequest;
use TYPO3\McpBench\Harness\ProvisionPlan;
use TYPO3\McpBench\Sandbox\Sandbox;
use TYPO3\McpBench\Support\BenchException;
use TYPO3\McpBench\Support\Fs;
use TYPO3\McpBench\Support\Json;

/**
 * Measures the fixed cost of being installed.
 *
 * The same trivial prompt is sent twice from two workspaces — one bare, one
 * carrying the arm's provision — and the difference in total prompt size is
 * what the tool schemas and skills cost on every request of every session,
 * whether anything uses them or not. That number is the other half of the
 * claim: a provision that raises success by ten points while adding twelve
 * thousand tokens to every request has not obviously won.
 *
 * Prompt size is counted as input + cache read + cache write. Counting plain
 * input alone would collapse to nearly zero on a warm cache and report a tax
 * of zero for a server that is very much still there.
 */
#[AsCommand(name: 'tax', description: 'Measure the fixed context cost each provision adds')]
final class TaxCommand extends BenchCommand
{
    private const PROMPT = 'Reply with exactly: ok';

    protected function configure(): void
    {
        $this
            ->addOption('reps', 'r', InputOption::VALUE_REQUIRED, 'Probes per arm', '3')
            ->addOption('run', null, InputOption::VALUE_REQUIRED, 'Attach the result to this run id; defaults to the most recent run')
            ->addOption('provision', 'p', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Restrict to these provisions')
            ->addOption('no-attach', null, InputOption::VALUE_NONE, 'Print only; do not write into a run directory');
    }

    protected function handle(InputInterface $input, OutputInterface $output): int
    {
        $config = $this->bench->config();
        $reps = max(1, (int)$input->getOption('reps'));
        $wanted = array_map(strval(...), (array)$input->getOption('provision'));

        // When the result is going to be attached to a run, measure that run's
        // arms rather than the current matrix: a tax figure filed next to
        // results it was not measured for is worse than no figure at all.
        $run = $input->getOption('no-attach')
            ? null
            : ($input->getOption('run') !== null
                ? $this->bench->runs()->find((string)$input->getOption('run'))
                : $this->bench->runs()->latest());

        $armsInRun = $run !== null
            ? array_map(strval(...), array_column((array)$run->manifest()['arms'], 'id'))
            : [];

        $arms = array_values(array_filter(
            $this->bench->matrix()->expand($config),
            static fn (Arm $arm): bool => !$arm->isControl()
                && ($wanted === [] || \in_array($arm->provision->name, $wanted, true))
                && ($armsInRun === [] || \in_array($arm->id(), $armsInRun, true)),
        ));
        if ($arms === [] && $armsInRun === []) {
            throw new BenchException('nothing to measure — every arm in the matrix is a control arm');
        }
        if ($arms === []) {
            throw new BenchException(sprintf(
                'no non-control arm of run %s matches the current matrix and filters',
                $run->id,
            ));
        }

        $this->io->title('Fixed context tax');
        $measurements = [];

        foreach ($arms as $arm) {
            $adapter = $this->bench->adapters()->get($arm->harness->adapter);
            $plan = $this->bench->provisioner()->plan($arm);

            $bare = $this->bench->paths->var('tax', 'bare-' . $arm->harness->name);
            $equipped = $this->bench->paths->var('tax', Fs::slug($arm->id()));
            Fs::remove($bare, $equipped);
            Fs::ensureDirectory($bare);
            Fs::ensureDirectory($equipped);

            $adapter->provision(new ProvisionPlan('control'), $arm->harness, $bare);
            $adapter->provision($plan, $arm->harness, $equipped);

            $bareTokens = $this->probe($arm, $bare, $reps, 'bare');
            $equippedTokens = $this->probe($arm, $equipped, $reps, 'equipped');

            $measurements[] = [
                'arm' => $arm->id(),
                'harness' => $arm->harness->name,
                'model' => $arm->model->name,
                'provision' => $arm->provision->name,
                'baseline_tokens' => $bareTokens,
                'provisioned_tokens' => $equippedTokens,
                'tax_tokens' => $equippedTokens - $bareTokens,
                'reps' => $reps,
            ];

            $this->io->writeln(sprintf(
                ' %-40s without %7d   with %7d   <info>tax %+d</info>',
                $arm->id(),
                $bareTokens,
                $equippedTokens,
                $equippedTokens - $bareTokens,
            ));

            if ($equippedTokens - $bareTokens < 200) {
                $this->io->writeln('   <comment>suspiciously small — verify the server actually attached (`bench mcp:inspect`)</comment>');
            }
        }

        $payload = [
            'measured_at' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format(\DateTimeInterface::ATOM),
            'prompt' => self::PROMPT,
            'measurements' => $measurements,
        ];

        if ($run !== null) {
            Json::writeFile($run->directory . '/tax.json', $payload);
            Json::writeFile($run->summaryFile(), $this->bench->aggregator()->summarise($run));
            $this->bench->webExporter()->exportIndex();
            $this->io->newLine();
            $this->io->writeln(sprintf(' attached to run <info>%s</info>', $run->id));
        }

        return Command::SUCCESS;
    }

    private function probe(Arm $arm, string $workspace, int $reps, string $what): int
    {
        $adapter = $this->bench->adapters()->get($arm->harness->adapter);
        $total = 0;

        for ($rep = 1; $rep <= $reps; ++$rep) {
            $sandbox = Sandbox::create($this->bench->paths, 'tax', $arm->id() . '-' . $what, $arm->harness->sandbox);
            $stream = $this->bench->paths->var('streams', 'tax', sprintf('%s__%s__%d.jsonl', Fs::slug($arm->id()), $what, $rep));
            $result = $adapter->invoke(
                new AgentRequest(
                    arm: $arm,
                    prompt: self::PROMPT,
                    workspace: $workspace,
                    sandbox: $sandbox,
                    timeoutSeconds: 180,
                    streamFile: $stream,
                    stderrFile: $stream . '.stderr',
                ),
                $arm->harness,
            );
            $total += $result->usage->totalInputTokens();
        }

        return intdiv($total, $reps);
    }
}
