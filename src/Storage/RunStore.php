<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Storage;

use TYPO3\McpBench\Support\Fs;
use TYPO3\McpBench\Support\Json;
use TYPO3\McpBench\Support\Paths;

/**
 * One directory per measurement run, named for the moment it started.
 *
 * `runs/2026-08-18T16-45-00Z--pilot/` holds the manifest (what was measured and
 * against which revisions), the ledger (one JSONL row per run), the answers as
 * plain text, and the aggregated summary the web app reads. Raw event streams
 * live under `var/` and are referenced by name: they are large, they are only
 * needed while debugging a parser, and keeping them out of git is what makes
 * committing the history of every run practical.
 *
 * The timestamp is the identity. Two runs of the same matrix an hour apart are
 * two results, not one overwritten — which is the whole point of tracking a
 * benchmark over time.
 */
final readonly class RunStore
{
    public function __construct(
        private Paths $paths,
    ) {}

    public function createRun(string $label = '', ?\DateTimeImmutable $startedAt = null): RunHandle
    {
        $startedAt ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        // Sortable, filesystem-safe, and unambiguous about the timezone.
        $stamp = $startedAt->format('Y-m-d\THis\Z');
        $id = $label !== '' ? sprintf('%s--%s', $stamp, Fs::slug($label)) : $stamp;

        $directory = $this->paths->runs() . '/' . $id;
        $suffix = 2;
        while (is_dir($directory)) {
            $directory = sprintf('%s/%s-%d', $this->paths->runs(), $id, $suffix++);
        }
        Fs::ensureDirectory($directory . '/responses');

        return new RunHandle(
            id: basename($directory),
            directory: $directory,
            streamDirectory: $this->paths->var('streams', basename($directory)),
            startedAt: $startedAt,
        );
    }

    /** @return list<RunHandle> newest first */
    public function list(): array
    {
        $runs = [];
        foreach (glob($this->paths->runs() . '/*', \GLOB_ONLYDIR) ?: [] as $directory) {
            if (!is_file($directory . '/manifest.json')) {
                continue;
            }
            $manifest = Json::readFile($directory . '/manifest.json');
            $startedAt = \DateTimeImmutable::createFromFormat(
                \DateTimeInterface::ATOM,
                (string)($manifest['started_at'] ?? ''),
            ) ?: new \DateTimeImmutable('@0');
            $runs[] = new RunHandle(
                id: basename($directory),
                directory: $directory,
                streamDirectory: $this->paths->var('streams', basename($directory)),
                startedAt: $startedAt,
            );
        }
        usort($runs, static fn (RunHandle $a, RunHandle $b): int => $b->id <=> $a->id);

        return $runs;
    }

    public function find(string $id): ?RunHandle
    {
        foreach ($this->list() as $run) {
            if ($run->id === $id) {
                return $run;
            }
        }

        return null;
    }

    public function latest(): ?RunHandle
    {
        return $this->list()[0] ?? null;
    }
}
