<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Cases;

use TYPO3\McpBench\Support\BenchException;

/**
 * One benchmark question: the prompt, the ground truth, and the rule that
 * decides whether an answer is right.
 *
 * All three live in one file on purpose. Split across prompt.md, oracle.sh and
 * check.sh it becomes too easy to sharpen the prompt and leave the check
 * measuring the old question — a failure mode that looks like a result.
 */
final readonly class BenchCase
{
    /**
     * @param list<string> $tags
     * @param list<string> $targets target names this case applies to; empty = all
     */
    public function __construct(
        public string $id,
        public string $file,
        public string $family,
        public string $prompt,
        public Expectation $expect,
        public ?string $title = null,
        public array $tags = [],
        public array $targets = [],
        public bool $mutates = false,
        public ?int $timeoutSeconds = null,
        public ?Script $oracle = null,
        public ?Script $precondition = null,
        public ?Trap $trap = null,
        public ?string $notes = null,
    ) {}

    public function appliesTo(string $targetName): bool
    {
        return $this->targets === [] || \in_array($targetName, $this->targets, true);
    }

    public function displayTitle(): string
    {
        return $this->title ?? $this->id;
    }

    /**
     * Whether a verdict can be reached without a judge model. Reported per run
     * so a sweep can say how much of its own grading it paid a model for.
     */
    public function isDeterministic(): bool
    {
        return $this->expect->judgeRubric === null;
    }

    public function needsJudge(): bool
    {
        return $this->expect->judgeRubric !== null;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'title' => $this->displayTitle(),
            'family' => $this->family,
            'tags' => $this->tags,
            // Which targets this question applies to, empty meaning all of
            // them. Without it a report cannot say what an arm was supposed to
            // answer, and an arm that skipped a question it was never asked
            // reads exactly like one that never got round to it.
            'targets' => $this->targets,
            'mutates' => $this->mutates,
            'deterministic' => $this->isDeterministic(),
            'has_trap' => $this->trap !== null,
            'file' => basename($this->file),
            // The question itself, so a run directory answers what was asked
            // without the repository beside it. Reading an answer is the only
            // way to tell a wrong verdict from a wrong agent, and it cannot be
            // done against a case id.
            'prompt' => $this->prompt,
            // The rubric, where one exists, is what a judge was told to apply.
            // A verdict is not reviewable without it.
            'judge_rubric' => $this->expect->judgeRubric,
            'notes' => $this->notes !== '' ? $this->notes : null,
        ];
    }

    public function assertValid(): void
    {
        if ($this->id === '' || !preg_match('/^[a-z0-9][a-z0-9-]*$/', $this->id)) {
            throw new BenchException(sprintf('%s: id must be lowercase kebab-case, got "%s"', $this->file, $this->id));
        }
        if (trim($this->prompt) === '') {
            throw new BenchException(sprintf('%s: prompt is empty', $this->file));
        }
        if ($this->expect->isEmpty()) {
            throw new BenchException(sprintf(
                '%s: defines no expectation — an ungraded case costs money and reports nothing',
                $this->file,
            ));
        }
        foreach ($this->expect->matches as $pattern) {
            if (@preg_match($pattern, '') === false) {
                throw new BenchException(sprintf('%s: expect.matches contains an invalid pattern: %s', $this->file, $pattern));
            }
        }
    }
}
