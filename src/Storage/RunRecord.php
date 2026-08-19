<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Storage;

use TYPO3\McpBench\Cases\BenchCase;
use TYPO3\McpBench\Config\Arm;
use TYPO3\McpBench\Grading\Verdict;
use TYPO3\McpBench\Harness\AgentResult;
use TYPO3\McpBench\Harness\ToolCall;
use TYPO3\McpBench\Provision\ProvisionOutcome;

/**
 * One row of the ledger: one case, under one arm, on one repetition.
 *
 * The row is flat and self-describing rather than referring back to the config
 * — arm, model id, provision and target are written out in full. A ledger read
 * two years from now, next to a bench.yaml that has moved on, still says
 * exactly what was measured.
 */
final readonly class RunRecord
{
    /** @param list<ToolCall> $toolCalls */
    public function __construct(
        public string $runId,
        public string $startedAt,
        public BenchCase $case,
        public Arm $arm,
        public int $rep,
        public AgentResult $result,
        public Verdict $verdict,
        public ProvisionOutcome $provision,
        public array $toolCalls,
        public string $responseFile,
        public ?string $streamFile,
        public bool $void = false,
        public ?string $voidReason = null,
        /**
         * The revision of the tool this row measured — a commit for a checkout,
         * a released version for a package.
         *
         * On the row rather than only in the manifest, because rows get merged.
         * One contributor submits dev-companion, another ai-mate, and a merged
         * table that cannot say which version produced which number is a table
         * of anecdotes.
         */
        public ?string $subjectVersion = null,
        /**
         * Every workspace path the agent itself changed.
         *
         * Measured as the difference between two dry runs — one taken after
         * provisioning and case setup, one after the agent stopped — so what is
         * left is the agent's work and not the harness configuration or the
         * fixture seeding that preceded it.
         *
         * A response says what an agent claims to have done. This says what it
         * did, which for a code-change case is the only version that counts.
         *
         * @var list<string>
         */
        public array $workspaceChanges = [],
        /**
         * The patch of what the agent changed, written beside the answers.
         *
         * A list of paths says a file was touched; the patch says whether the
         * change was right, which for a code-change case is the whole question.
         * It sits in its own file rather than in the ledger because a ledger is
         * read line by line and a patch is not.
         */
        public ?string $diffFile = null,
        /**
         * What every tool answered, one JSON line per call, in call order.
         *
         * The ledger says a call returned eight kilobytes; only the eight
         * kilobytes say whether the tool answered the question or buried it.
         * Kept out of the ledger for the same reason the patch is: hundreds of
         * rows are loaded to draw one table, and none of them need this.
         */
        public ?string $callsFile = null,
        /**
         * The sandbox directory this attempt ran in.
         *
         * Its name says nothing, on purpose — the agent reads it as `$HOME` and
         * a name would tell it which arm it is. The mapping lives here instead,
         * where only the benchmark reads it, so a failure is still findable.
         */
        public string $sandboxDirectory = '',
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $mcpCalls = $this->result->mcpCalls();

        return [
            'run_id' => $this->runId,
            'started_at' => $this->startedAt,
            'case' => $this->case->id,
            'case_title' => $this->case->displayTitle(),
            'family' => $this->case->family,
            'tags' => $this->case->tags,
            'rep' => $this->rep,

            'arm' => $this->arm->id(),
            'arm_label' => $this->arm->label(),
            'harness' => $this->arm->harness->name,
            'model' => $this->arm->model->name,
            'model_id' => $this->arm->model->id,
            'provision' => $this->arm->provision->name,
            'subject' => $this->arm->provision->subject,
            'subject_version' => $this->subjectVersion,
            'target' => $this->arm->target->name,
            'is_control' => $this->arm->isControl(),

            'ok' => !$this->result->failed && !$this->void,
            'void' => $this->void,
            'void_reason' => $this->voidReason,
            'error' => $this->result->error,

            'passed' => $this->verdict->passed,
            'hallucinated' => $this->verdict->hallucinated,
            'judge_pending' => $this->verdict->judgePending,
            'judge_score' => $this->verdict->judgeScore,
            'verdict_reason' => $this->verdict->reason,
            'checks' => array_map(static fn ($c): array => $c->toArray(), $this->verdict->checks),

            'turns' => $this->result->turns,
            'duration_ms' => $this->result->durationMs,
            ...$this->result->usage->toArray(),

            'tool_calls' => \count($this->toolCalls),
            'mcp_calls' => \count($mcpCalls),
            'skill_calls' => \count($this->result->skillCalls()),
            'skills_used' => $this->result->skillsUsed(),
            'tool_output_bytes' => $this->result->toolOutputBytes(),
            'context_tokens' => $this->result->contextTokens(),
            'tools' => array_map(static fn (ToolCall $c): array => $c->toArray(), $this->toolCalls),
            'tool_counts' => $this->result->toolCounts(),

            'provision_valid' => $this->provision->isValid(),
            'provision_problems' => $this->provision->problems,
            'attached_servers' => $this->provision->attachedServers,

            'workspace_changes' => $this->workspaceChanges,
            'diff_file' => $this->diffFile !== null ? basename($this->diffFile) : null,
            'calls_file' => $this->callsFile !== null ? basename($this->callsFile) : null,
            'sandbox_dir' => $this->sandboxDirectory,

            'response_file' => basename($this->responseFile),
            'stream_file' => $this->streamFile !== null ? basename($this->streamFile) : null,
        ];
    }
}
