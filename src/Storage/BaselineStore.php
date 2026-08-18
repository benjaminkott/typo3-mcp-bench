<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Storage;

use TYPO3\McpBench\Support\BenchException;
use TYPO3\McpBench\Support\Json;
use TYPO3\McpBench\Support\Paths;

/**
 * The run everything else is compared against over time.
 *
 * The benchmark carries two notions of "baseline" and they answer different
 * questions. The control arm inside a run answers "what does this provision add
 * right now", immune to model drift because both arms ran minutes apart. The
 * pinned baseline answers "are we better than we were in March", which is the
 * question a project actually cares about — and is exactly the one a
 * within-run comparison cannot reach.
 *
 * Pinning is explicit and recorded with a note, because a baseline chosen
 * silently is a baseline nobody trusts six months later.
 */
final readonly class BaselineStore
{
    public function __construct(
        private Paths $paths,
        private RunStore $runs,
    ) {}

    public function pin(string $runId, string $note = ''): void
    {
        $run = $this->runs->find($runId) ?? throw new BenchException(sprintf('no run "%s"', $runId));
        Json::writeFile($this->paths->baselineFile(), [
            'run_id' => $run->id,
            'pinned_at' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format(\DateTimeInterface::ATOM),
            'note' => $note,
            'manifest' => $run->manifest()['matrix'] ?? null,
        ]);
    }

    public function unpin(): void
    {
        if (is_file($this->paths->baselineFile())) {
            unlink($this->paths->baselineFile());
        }
    }

    /** @return array{run_id: string, pinned_at: string, note: string}|null */
    public function pinned(): ?array
    {
        if (!is_file($this->paths->baselineFile())) {
            return null;
        }
        $data = Json::readFile($this->paths->baselineFile());
        $runId = $data['run_id'] ?? null;
        if (!\is_string($runId)) {
            return null;
        }

        return [
            'run_id' => $runId,
            'pinned_at' => (string)($data['pinned_at'] ?? ''),
            'note' => (string)($data['note'] ?? ''),
        ];
    }

    public function pinnedRun(): ?RunHandle
    {
        $pinned = $this->pinned();

        return $pinned === null ? null : $this->runs->find($pinned['run_id']);
    }
}
