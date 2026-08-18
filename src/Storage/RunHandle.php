<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Storage;

use TYPO3\McpBench\Support\Fs;
use TYPO3\McpBench\Support\Json;

/** Read and write access to one run's directory. */
final readonly class RunHandle
{
    public function __construct(
        public string $id,
        public string $directory,
        public string $streamDirectory,
        public \DateTimeImmutable $startedAt,
    ) {}

    public function ledgerFile(): string
    {
        return $this->directory . '/ledger.jsonl';
    }

    public function manifestFile(): string
    {
        return $this->directory . '/manifest.json';
    }

    public function summaryFile(): string
    {
        return $this->directory . '/summary.json';
    }

    public function responseFile(string $case, string $armId, int $rep): string
    {
        return sprintf('%s/responses/%s__%s__rep-%d.txt', $this->directory, $case, Fs::slug($armId), $rep);
    }

    public function streamFile(string $case, string $armId, int $rep, string $extension = 'jsonl'): string
    {
        return sprintf('%s/%s__%s__rep-%d.%s', $this->streamDirectory, $case, Fs::slug($armId), $rep, $extension);
    }

    public function append(RunRecord $record): void
    {
        Json::appendJsonl($this->ledgerFile(), $record->toArray());
    }

    /** @return list<array<string, mixed>> */
    public function rows(): array
    {
        return Json::readJsonl($this->ledgerFile());
    }

    /** @param array<string, mixed> $manifest */
    public function writeManifest(array $manifest): void
    {
        Json::writeFile($this->manifestFile(), $manifest);
    }

    /** @return array<string, mixed> */
    public function manifest(): array
    {
        return is_file($this->manifestFile()) ? Json::readFile($this->manifestFile()) : [];
    }

    /**
     * Rewrites the ledger after judging. Kept whole rather than patched in
     * place: a partial write to a JSONL file is a corrupt file.
     *
     * @param list<array<string, mixed>> $rows
     */
    public function rewrite(array $rows): void
    {
        $out = '';
        foreach ($rows as $row) {
            $out .= Json::encode($row) . "\n";
        }
        Fs::write($this->ledgerFile(), $out);
    }
}
