<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Sandbox;

/** The outcome of one child process, including the failure modes worth reporting. */
final readonly class ProcessResult
{
    /** @param list<string> $command */
    public function __construct(
        public int $exitCode,
        public string $stdout,
        public string $stderr,
        public int $durationMs,
        public bool $timedOut = false,
        public array $command = [],
        public ?string $timeoutKind = null,
    ) {}

    public function isSuccessful(): bool
    {
        return $this->exitCode === 0 && !$this->timedOut;
    }

    /** A one-line reason suitable for a ledger row. */
    public function failureReason(): ?string
    {
        if ($this->timedOut) {
            // "idle" means the process stopped emitting and was killed early;
            // "total" means it kept going past its whole budget. Different
            // problems, different fixes.
            return $this->timeoutKind === 'idle' ? 'timeout (stalled)' : 'timeout';
        }
        if ($this->exitCode !== 0) {
            $tail = trim(substr($this->stderr, -400));

            return sprintf('exit %d%s', $this->exitCode, $tail !== '' ? ': ' . $tail : '');
        }

        return null;
    }
}
