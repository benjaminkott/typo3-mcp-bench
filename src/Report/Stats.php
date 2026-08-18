<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Report;

/**
 * The summary statistics the report is allowed to use.
 *
 * Medians rather than means throughout. Agent runs have a long right tail — one
 * run that loops for five minutes before answering is normal — and a mean lets
 * that single run swallow the signal from the other nine.
 */
final class Stats
{
    /** @param list<int|float> $values */
    public static function median(array $values): float
    {
        if ($values === []) {
            return 0.0;
        }
        sort($values);
        $count = \count($values);
        $middle = intdiv($count, 2);

        return $count % 2 === 0
            ? ((float)$values[$middle - 1] + (float)$values[$middle]) / 2
            : (float)$values[$middle];
    }

    /** @param list<int|float> $values */
    public static function sum(array $values): float
    {
        return array_sum($values);
    }

    public static function rate(int $part, int $whole): ?float
    {
        return $whole === 0 ? null : round($part / $whole, 4);
    }
}
