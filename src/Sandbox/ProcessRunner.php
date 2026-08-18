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
 *
 * Two clocks, because they catch different failures. The total timeout bounds a
 * run that keeps working forever. The idle timeout bounds one that stopped
 * working and is merely still connected — the observed failure was a request
 * that emitted one event and then nothing for eight minutes. Waiting out the
 * full budget for that wastes the difference, and raising the total timeout to
 * accommodate genuinely long runs makes it worse. An agent that is working
 * emits events continuously, so silence is the signal, not elapsed time.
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
        ?int $idleTimeoutSeconds = null,
    ): ProcessResult {
        // PWD must be set explicitly. proc_open's cwd changes the working
        // directory but leaves PWD pointing at the parent's, and tools that
        // locate their project config from PWD rather than getcwd() then read
        // the wrong directory entirely — which shows up as an MCP server that
        // was configured, verified, and silently never loaded.
        $env['PWD'] = $workingDirectory;

        $process = new Process($command, $workingDirectory, $env, $input, (float)$timeoutSeconds);
        if ($idleTimeoutSeconds !== null && $idleTimeoutSeconds > 0) {
            $process->setIdleTimeout((float)$idleTimeoutSeconds);
        }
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
        $timeoutKind = null;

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
        } catch (ProcessTimedOutException $e) {
            $timedOut = true;
            // Which clock ran out says whether the agent was working or stuck,
            // and that distinction is worth keeping in the ledger.
            $timeoutKind = $e->isIdleTimeout() ? 'idle' : 'total';
        }

        return new ProcessResult(
            exitCode: $process->getExitCode() ?? ($timedOut ? 124 : 1),
            stdout: $stdout,
            stderr: $stderr,
            durationMs: (int)round((microtime(true) - $startedAt) * 1000),
            timedOut: $timedOut,
            command: $command,
            timeoutKind: $timeoutKind,
        );
    }
}
