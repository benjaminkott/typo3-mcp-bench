<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Sandbox;

use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use TYPO3\McpBench\Support\Fs;

/**
 * Runs a child process under a timeout, streaming stdout to a file.
 *
 * A hung agent — a model loop, a stuck MCP server — must cost one run, not a
 * whole sweep, so the timeout is mandatory and a timed-out process is reported
 * as a result rather than thrown as an exception: the sweep records it and
 * moves on. Output goes to a file as it arrives so a killed run still leaves
 * the events it managed to emit.
 */
final readonly class ProcessRunner
{
    /**
     * @param list<string>          $command
     * @param array<string, string> $env
     */
    public function run(
        array $command,
        string $workingDirectory,
        array $env,
        int $timeoutSeconds,
        ?string $stdoutFile = null,
        ?string $stderrFile = null,
        ?string $input = null,
    ): ProcessResult {
        // PWD must be set explicitly. proc_open's cwd changes the working
        // directory but leaves PWD pointing at the parent's, and tools that
        // locate their project config from PWD rather than getcwd() then read
        // the wrong directory entirely — which shows up as an MCP server that
        // was configured, verified, and silently never loaded.
        $env['PWD'] = $workingDirectory;

        $process = new Process($command, $workingDirectory, $env, $input, (float)$timeoutSeconds);
        // The child inherits nothing it was not given: Symfony would otherwise
        // merge $_ENV over ours and put the real HOME back.
        $process->setOptions(['create_new_console' => false]);

        $stdout = '';
        $stderr = '';
        if ($stdoutFile !== null) {
            Fs::ensureDirectory(\dirname($stdoutFile));
            file_put_contents($stdoutFile, '');
        }
        if ($stderrFile !== null) {
            Fs::ensureDirectory(\dirname($stderrFile));
            file_put_contents($stderrFile, '');
        }

        $startedAt = microtime(true);
        $timedOut = false;

        try {
            $process->run(static function (string $type, string $buffer) use (&$stdout, &$stderr, $stdoutFile, $stderrFile): void {
                if ($type === Process::OUT) {
                    $stdout .= $buffer;
                    if ($stdoutFile !== null) {
                        file_put_contents($stdoutFile, $buffer, \FILE_APPEND);
                    }
                } else {
                    $stderr .= $buffer;
                    if ($stderrFile !== null) {
                        file_put_contents($stderrFile, $buffer, \FILE_APPEND);
                    }
                }
            });
        } catch (ProcessTimedOutException) {
            $timedOut = true;
        }

        return new ProcessResult(
            exitCode: $process->getExitCode() ?? ($timedOut ? 124 : 1),
            stdout: $stdout,
            stderr: $stderr,
            durationMs: (int)round((microtime(true) - $startedAt) * 1000),
            timedOut: $timedOut,
            command: $command,
        );
    }
}
