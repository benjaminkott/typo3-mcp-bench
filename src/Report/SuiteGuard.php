<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Report;

use TYPO3\McpBench\Storage\Fingerprint;
use TYPO3\McpBench\Storage\RunHandle;

/**
 * The checks a set of submissions must survive before its rows become one
 * suite result.
 *
 * The fingerprint decides whether two runs measured the same thing. These
 * decide whether two runs mean the same thing by the names they use, which the
 * fingerprint deliberately cannot: models, harnesses and subjects are the axes
 * contributors are supposed to differ on, so they are excluded from it. What is
 * not allowed is differing while claiming the same name.
 *
 * Problems are returned rather than thrown, because two callers need different
 * things from them. `bench report --suite` refuses outright — a table it cannot
 * defend must not be printed. The web export has to keep going and describe
 * every suite it found, including the ones that cannot be merged, so a reviewer
 * can see what to fix.
 */
final readonly class SuiteGuard
{
    /**
     * @param list<RunHandle> $submissions
     *
     * @return list<string> empty when these submissions may be merged
     */
    public function problems(array $submissions): array
    {
        return [
            ...$this->disagreeingModels($submissions),
            ...$this->disagreeingSubjects($submissions),
            ...$this->disagreeingJudges($submissions),
        ];
    }

    /**
     * The same model name must mean the same model everywhere in a suite.
     *
     * An arm id is harness.model.provision.target, so rows merge on the model's
     * *name*. Its reasoning budget is not in that name: `--variant high` for
     * opencode, `--effort` for claude. Two contributors can therefore both
     * submit `deepseek-free` — one thinking hard, one not — and the rows merge
     * into a single arm whose median is over two different experiments.
     *
     * `bench.local.yaml` is deep-merged and not committed, so this is a single
     * uncommitted line away.
     *
     * @param list<RunHandle> $submissions
     *
     * @return list<string>
     */
    private function disagreeingModels(array $submissions): array
    {
        $seen = [];
        foreach ($submissions as $run) {
            foreach ((array)($run->manifest()['models'] ?? []) as $name => $definition) {
                $seen[(string)$name][Fingerprint::digestOf((array)$definition)][] = $run->id;
            }
        }

        $problems = [];
        foreach ($seen as $name => $identities) {
            if (\count($identities) < 2) {
                continue;
            }
            $problems[] = sprintf(
                "model \"%s\" is defined differently across the suite, so its rows are not one arm:\n  %s\n"
                . '  Reasoning budget lives outside the arm id — check `variant`/`effort` and the model id,'
                . ' and give the two settings two names.',
                $name,
                implode("\n  ", $this->where($identities)),
            );
        }

        return $problems;
    }

    /**
     * The same subject name must mean the same revision everywhere in a suite.
     *
     * The counterpart of the model check, and the more likely mistake: a tool
     * under active development moves weekly, so two people measuring
     * `dev-companion` a fortnight apart are measuring two pieces of software.
     * The arm id carries the name and not the revision, so those rows merge
     * without complaint and the median covers both.
     *
     * Comparing two revisions is a good question — it just needs two names.
     * Declare them as separate subjects with separate refs and they become
     * separate arms, which is what puts them side by side in the table.
     *
     * @param list<RunHandle> $submissions
     *
     * @return list<string>
     */
    private function disagreeingSubjects(array $submissions): array
    {
        $seen = [];
        foreach ($submissions as $run) {
            foreach ((array)($run->manifest()['subjects'] ?? []) as $name => $definition) {
                $version = (string)(((array)$definition)['version'] ?? '');
                $seen[(string)$name][$version === '' ? '(unrecorded)' : $version][] = $run->id;
            }
        }

        $problems = [];
        foreach ($seen as $name => $versions) {
            if (\count($versions) < 2) {
                continue;
            }
            $problems[] = sprintf(
                "subject \"%s\" was a different revision in different runs, so its rows are not one arm:\n  %s\n"
                . '  To compare two revisions, declare them as two subjects with two names —'
                . ' that is what makes them two arms in the same table.',
                $name,
                implode("\n  ", $this->where($versions)),
            );
        }

        return $problems;
    }

    /**
     * One judge for the whole suite.
     *
     * Unlike a model or a subject, the judge is not an axis anyone is meant to
     * vary — it is the instrument that reads the answers a checker cannot. Two
     * contributors grading the same diagnosis case with a flash model and a
     * frontier one produce a difference in the table that belongs to neither
     * arm, and the arm ids are identical, so nothing else would flag it.
     *
     * @param list<RunHandle> $submissions
     *
     * @return list<string>
     */
    private function disagreeingJudges(array $submissions): array
    {
        $seen = [];
        foreach ($submissions as $run) {
            $judge = (array)($run->manifest()['judge'] ?? []);
            if ($judge === [] || ($judge['enabled'] ?? true) === false) {
                // A run with nothing judge-graded in it carries no verdict that
                // could disagree, and refusing it would block merging a sweep of
                // pure lookup cases with anyone at all.
                continue;
            }
            $seen[Fingerprint::digestOf($judge)][] = $run->id;
        }

        if (\count($seen) < 2) {
            return [];
        }

        return [sprintf(
            "the suite was graded by more than one judge, so its verdicts are not one measurement:\n  %s\n"
            . '  Agree on `judge.model` before submitting — a judge is the instrument, not an axis.',
            implode("\n  ", $this->where($seen)),
        )];
    }

    /**
     * @param array<string, list<string>> $byIdentity
     *
     * @return list<string>
     */
    private function where(array $byIdentity): array
    {
        $out = [];
        foreach ($byIdentity as $identity => $runIds) {
            $out[] = sprintf('%s in %s', $identity, implode(', ', $runIds));
        }

        return $out;
    }
}
