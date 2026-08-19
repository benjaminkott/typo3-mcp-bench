<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Storage;

use TYPO3\McpBench\Cases\BenchCase;
use TYPO3\McpBench\Cases\CaseLoader;
use TYPO3\McpBench\Config\BenchConfig;
use TYPO3\McpBench\Support\Json;

/**
 * Fills in what a recorded run could have said and did not.
 *
 * Run directories are committed and read for years, so the format they were
 * written in falls behind the one reading them. Most of that gap is harmless —
 * the explorer copes with a missing field — but two parts are not: a run that
 * cannot say what question it asked cannot be reviewed, and a suite result
 * whose members have no name shows a hash where a name belongs.
 *
 * The rule every migration here obeys is that no number moves. A recorded
 * measurement is evidence; changing one because a later version would have
 * computed it differently turns the archive into a claim about today. So this
 * only writes facts it can *establish*, never ones it can infer:
 *
 *   - Prompts are copied from the case files only when the run's `cases` digest
 *     matches those files. Equal digests mean the text is byte-identical; a
 *     different digest means the wording moved and copying today's would put
 *     words in an agent's mouth it never read.
 *   - A suite name is written only when the run's case ids match a declared
 *     suite exactly. A subset could have come from any suite narrowed by
 *     `--case`, and guessing which would be a provenance claim nobody checked.
 *   - Terminal escapes are stripped from check output. That is presentation,
 *     not measurement: the bytes a colouring check wrote are not a result.
 *
 * Everything it cannot establish is reported and left alone.
 */
final readonly class RunMigration
{
    public function __construct(
        private BenchConfig $config,
        private CaseLoader $cases,
    ) {}

    /**
     * @return array<string, list<string>> what changed, and what could not, per run
     */
    public function migrate(RunHandle $run, bool $apply): array
    {
        $manifest = $run->manifest();
        $done = [];
        $skipped = [];

        $caseFiles = $this->caseFilesMatch($manifest);

        if ($caseFiles === null) {
            // Two different situations, and a reader can act on one of them: a
            // run with no fingerprint predates the record and nothing can be
            // established about it, while a digest that merely differs means
            // the cases moved and the old wording is in git.
            $skipped[] = isset($manifest['fingerprint']['parts']['cases'])
                ? 'the cases have changed since this ran, so its wording is not the wording in this checkout — prompts and suite name left alone'
                : 'recorded before fingerprinting, so nothing about what it asked can be established — left alone';
        } else {
            [$manifest, $filled] = $this->fillPrompts($manifest, $caseFiles);
            if ($filled > 0) {
                $done[] = sprintf('recorded the prompt for %d case(s)', $filled);
            }

            $suite = $this->establishSuite($manifest, $caseFiles);
            if ($suite === null) {
                if (!isset($manifest['suite'])) {
                    $skipped[] = 'no declared suite selects exactly these cases — suite name left unset';
                }
            } elseif (($manifest['suite']['name'] ?? null) !== $suite) {
                $manifest['suite'] = ['name' => $suite, 'partial' => false, 'description' => $this->config->suites[$suite]->description];
                $done[] = sprintf('named the suite "%s"', $suite);
            }
        }

        $stripped = $this->stripEscapes($run, $apply);
        if ($stripped > 0) {
            $done[] = sprintf('removed terminal escapes from %d check detail(s)', $stripped);
        }

        if ($apply && $done !== []) {
            $run->writeManifest($manifest);
        }

        return ['done' => $done, 'skipped' => $skipped];
    }

    /**
     * The case files this checkout has, when they are provably the ones the run
     * asked; null when they are not.
     *
     * @param array<string, mixed> $manifest
     *
     * @return array<string, BenchCase>|null
     */
    private function caseFilesMatch(array $manifest): ?array
    {
        $recorded = $manifest['fingerprint']['parts']['cases'] ?? null;
        if (!\is_string($recorded)) {
            return null;
        }

        $ids = [];
        foreach ((array)($manifest['cases'] ?? []) as $case) {
            $id = \is_array($case) ? ($case['id'] ?? null) : null;
            if (\is_string($id)) {
                $ids[] = $id;
            }
        }

        $loaded = [];
        $digests = [];
        foreach ($this->cases->load($ids) as $case) {
            if (!is_file($case->file)) {
                return null;
            }
            $loaded[$case->id] = $case;
            $digests[$case->id] = hash_file('sha256', $case->file);
        }

        return \count($loaded) === \count($ids) && Fingerprint::digestOf($digests) === $recorded ? $loaded : null;
    }

    /**
     * @param array<string, mixed>   $manifest
     * @param array<string, BenchCase> $cases
     *
     * @return array{array<string, mixed>, int}
     */
    private function fillPrompts(array $manifest, array $cases): array
    {
        $filled = 0;
        $out = [];
        foreach ((array)($manifest['cases'] ?? []) as $entry) {
            $entry = (array)$entry;
            $case = $cases[(string)($entry['id'] ?? '')] ?? null;
            if ($case !== null && !isset($entry['prompt'])) {
                $entry = [...$entry, ...array_intersect_key($case->toArray(), array_flip(['prompt', 'judge_rubric', 'notes']))];
                ++$filled;
            }
            $out[] = $entry;
        }
        $manifest['cases'] = $out;

        return [$manifest, $filled];
    }

    /**
     * @param array<string, mixed>     $manifest
     * @param array<string, BenchCase> $cases
     */
    private function establishSuite(array $manifest, array $cases): ?string
    {
        $asked = array_keys($cases);
        sort($asked);

        foreach ($this->config->suites as $name => $suite) {
            $selects = array_map(static fn (BenchCase $c): string => $c->id, $this->cases->load($suite->cases));
            sort($selects);
            if ($selects === $asked) {
                return $name;
            }
        }

        return null;
    }

    /**
     * Terminal colour written by a check script into a committed record.
     *
     * A browser renders an escape sequence as a box and a reader has to look
     * past it, so it goes. The verdict, the counts and the timings are
     * untouched — only the bytes between them.
     */
    private function stripEscapes(RunHandle $run, bool $apply): int
    {
        $rows = $run->rows();
        $changed = 0;

        foreach ($rows as $i => $row) {
            foreach ((array)($row['checks'] ?? []) as $j => $check) {
                $detail = \is_array($check) ? ($check['detail'] ?? null) : null;
                if (!\is_string($detail)) {
                    continue;
                }
                $clean = (string)preg_replace('/\e\[[0-9;]*[A-Za-z]/', '', $detail);
                if ($clean === $detail) {
                    continue;
                }
                $rows[$i]['checks'][$j]['detail'] = $clean;
                ++$changed;
            }
            $reason = $row['verdict_reason'] ?? null;
            if (\is_string($reason)) {
                $clean = (string)preg_replace('/\e\[[0-9;]*[A-Za-z]/', '', $reason);
                if ($clean !== $reason) {
                    $rows[$i]['verdict_reason'] = $clean;
                    ++$changed;
                }
            }
        }

        if ($apply && $changed > 0) {
            $lines = array_map(static fn (array $row): string => Json::encode($row), $rows);
            file_put_contents($run->ledgerFile(), implode("\n", $lines) . "\n");
        }

        return $changed;
    }
}
