<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Support;

/**
 * JSON and JSONL helpers with the error handling every call site would
 * otherwise repeat. Decoding never returns null-on-failure: a malformed ledger
 * line should say which file and why, not silently become an empty run.
 */
final class Json
{
    public static function encode(mixed $value, bool $pretty = false): string
    {
        $flags = \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_PARTIAL_OUTPUT_ON_ERROR;
        if ($pretty) {
            $flags |= \JSON_PRETTY_PRINT;
        }

        return json_encode($value, $flags) ?: '{}';
    }

    /** @return array<string, mixed> */
    public static function decode(string $json, string $context = 'json'): array
    {
        $decoded = json_decode($json, true);
        if (!\is_array($decoded)) {
            throw new BenchException(sprintf('%s is not a JSON object: %s', $context, json_last_error_msg()));
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /** @return array<string, mixed> */
    public static function readFile(string $file): array
    {
        $raw = @file_get_contents($file);
        if ($raw === false) {
            throw new BenchException(sprintf('cannot read %s', $file));
        }

        return self::decode($raw, $file);
    }

    public static function writeFile(string $file, mixed $value): void
    {
        Fs::ensureDirectory(\dirname($file));
        file_put_contents($file, self::encode($value, true) . "\n");
    }

    /**
     * Reads a JSONL file, skipping blank lines. Unparseable lines are skipped
     * rather than fatal — a run interrupted mid-write must not make every later
     * report unreadable.
     *
     * @return list<array<string, mixed>>
     */
    public static function readJsonl(string $file): array
    {
        if (!is_file($file)) {
            return [];
        }

        $rows = [];
        $handle = fopen($file, 'r');
        if ($handle === false) {
            throw new BenchException(sprintf('cannot read %s', $file));
        }

        while (($line = fgets($handle)) !== false) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $row = json_decode($line, true);
            if (\is_array($row)) {
                /** @var array<string, mixed> $row */
                $rows[] = $row;
            }
        }
        fclose($handle);

        return $rows;
    }

    public static function appendJsonl(string $file, mixed $row): void
    {
        Fs::ensureDirectory(\dirname($file));
        file_put_contents($file, self::encode($row) . "\n", \FILE_APPEND | \LOCK_EX);
    }
}
