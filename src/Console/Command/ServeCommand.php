<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Console\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use TYPO3\McpBench\Console\BenchCommand;
use TYPO3\McpBench\Sandbox\ProcessRunner;
use TYPO3\McpBench\Support\BenchException;

/**
 * Serves the built web app together with the run data.
 *
 * PHP's built-in server, deliberately: the app is static files over static
 * JSON, so serving it needs no runtime the benchmark does not already require.
 * The router hands `/data/*` to the runs directory and everything else to the
 * built app, which keeps results out of the build output and lets a new run
 * appear on reload rather than on rebuild.
 */
#[AsCommand(name: 'serve', description: 'Serve the results web app locally')]
final class ServeCommand extends BenchCommand
{
    protected function configure(): void
    {
        $this
            ->addOption('port', 'p', InputOption::VALUE_REQUIRED, 'Port to listen on', '8420')
            ->addOption('host', null, InputOption::VALUE_REQUIRED, 'Address to bind', '127.0.0.1');
    }

    protected function handle(InputInterface $input, OutputInterface $output): int
    {
        $dist = $this->bench->paths->web() . '/dist';
        if (!is_dir($dist)) {
            throw new BenchException(sprintf(
                "the web app is not built yet.\n  cd %s && npm install && npm run build",
                $this->bench->paths->web(),
            ));
        }

        $this->bench->webExporter()->exportIndex();

        $host = (string)$input->getOption('host');
        $port = (string)$input->getOption('port');
        $router = $this->bench->paths->web() . '/router.php';

        $this->io->success(sprintf('http://%s:%s', $host, $port));
        $this->io->writeln(' serving <info>' . $dist . '</info> with data from <info>' . $this->bench->paths->runs() . '</info>');
        $this->io->writeln(' press Ctrl+C to stop');

        // Blocks until interrupted; the timeout is the session length, not a
        // request budget.
        (new ProcessRunner())->run(
            ['php', '-S', $host . ':' . $port, '-t', $dist, $router],
            $this->bench->paths->root,
            [
                'PATH' => getenv('PATH') ?: '',
                'BENCH_WEB_DIST' => $dist,
                'BENCH_RUNS_DIR' => $this->bench->paths->runs(),
            ],
            timeoutSeconds: 86400,
            stdoutFile: $this->bench->paths->var('serve.log'),
            stderrFile: $this->bench->paths->var('serve.log'),
        );

        return Command::SUCCESS;
    }
}
