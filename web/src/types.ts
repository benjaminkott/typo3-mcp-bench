/**
 * The shapes the CLI writes. Kept deliberately close to the JSON rather than
 * prettified into a domain model: when a field here stops matching what PHP
 * emits, the mismatch should be obvious in one file instead of hidden behind a
 * mapping layer.
 */

export interface ArmSummary {
    id: string
    label: string
    harness: string
    model: string
    model_id?: string
    provision: string
    target: string
    is_control: boolean
    runs: number
    graded: number
    passed: number
    /** Questions this arm was asked: every case in the suite that applies to its target. */
    cases_expected: number
    /** How many of them carry a verdict — the ground the success rate stands on. */
    cases_graded: number
    /** Answered, and still waiting for a judge. */
    cases_pending: number
    /** Asked and never measured: not run, or every attempt void. */
    cases_missing: number
    pending_cases: string[]
    missing_cases: string[]
    coverage: number | null
    /** False while any question is unanswered: the rate is a progress report, not a result. */
    complete: boolean
    success_rate: number | null
    hallucination_rate: number | null
    median_cost_usd: number
    total_cost_usd: number
    cost_per_success: number | null
    median_turns: number
    median_duration_ms: number
    median_context_tokens: number
    median_input_tokens: number
    median_output_tokens: number
    total_turns: number
    total_duration_ms: number
    total_context_tokens: number
    total_input_tokens: number
    total_output_tokens: number
    mcp_calls: number
    skill_calls: number
    tool_output_bytes: number
    families: Record<string, FamilyMetrics>
    delta_vs_control: Delta | null
}

export interface FamilyMetrics {
    runs: number
    graded: number
    passed: number
    /** Questions this arm was asked: every case in the suite that applies to its target. */
    cases_expected: number
    /** How many of them carry a verdict — the ground the success rate stands on. */
    cases_graded: number
    /** Answered, and still waiting for a judge. */
    cases_pending: number
    /** Asked and never measured: not run, or every attempt void. */
    cases_missing: number
    pending_cases: string[]
    missing_cases: string[]
    coverage: number | null
    /** False while any question is unanswered: the rate is a progress report, not a result. */
    complete: boolean
    success_rate: number | null
    hallucination_rate: number | null
    median_cost_usd: number
    cost_per_success: number | null
    median_turns: number
    median_duration_ms: number
    median_context_tokens: number
    median_input_tokens: number
    total_turns: number
    total_duration_ms: number
    total_context_tokens: number
    total_input_tokens: number
    total_output_tokens: number
    mcp_calls?: number
}

export interface Delta {
    control_arm: string
    /**
     * How many cases both arms answered. The delta is taken over exactly those,
     * so it is not the difference between the two rates shown beside it, and a
     * small number here is what says the comparison is thin.
     */
    shared_cases: number
    /** True when the control it is measured against came from another submission. */
    across_runs?: boolean
    control_from?: string
    success_rate: number | null
    hallucination_rate: number | null
    median_cost_usd: number | null
    median_turns: number | null
    median_context_tokens: number | null
    median_input_tokens: number | null
    median_duration_ms: number | null
}

export interface CaseSummary {
    id: string
    title: string
    family: string
    tags: string[]
    arms: Record<string, FamilyMetrics>
}

export interface ToolSummary {
    name: string
    short_name: string
    server: string | null
    is_mcp: boolean
    skill: string | null
    is_skill: boolean
    calls: number
    failed_calls: number
    output_bytes: number
    mean_output_bytes: number
    context_tokens: number
    mean_context_tokens: number
    runs: number
    runs_passed: number
    success_rate_when_used: number | null
    arms: string[]
}

export interface TaxMeasurement {
    arm: string
    provision: string
    baseline_tokens: number
    provisioned_tokens: number
    tax_tokens: number
}

/**
 * What has to be equal before two submissions' rows may be merged: the cases they
 * asked, the fixture the questions are about, and the target they ran against.
 * Models, harnesses and subjects are deliberately absent — those are the axes
 * contributors are supposed to differ on.
 */
export interface Fingerprint {
    algorithm: string
    digest: string
    parts: Record<string, string>
}

export interface ManifestSubject {
    source: string
    package: string | null
    constraint: string | null
    install: string[]
    version: string | null
}

export interface ManifestJudge {
    enabled: boolean
    model?: string | null
    model_id?: string | null
    variant?: string | null
    effort?: string | null
    harness?: string | null
}

export interface ManifestTarget {
    driver: string
    project_name?: string
    typo3_version?: string
    php_version?: string
    revision?: string | null
}

export interface ManifestModel {
    id: string
    variant: string | null
    effort: string | null
    harnesses?: string[]
}

/** The native configuration a harness ran with, plus the doors left open in the sandbox. */
export interface HarnessPolicy {
    config: Record<string, unknown>
    args: string[]
    inherit_env: string[]
    linked_credentials: string[]
}

/**
 * The manifest, as far as the app reads it.
 *
 * Every field is optional and unknown keys are kept: a run recorded before a
 * section existed still renders, which is the point of committing run
 * directories in the first place.
 */
export interface ManifestCase {
    id: string
    title: string
    family: string
    tags?: string[]
    has_trap?: boolean
    file?: string
    /** Absent in runs recorded before the prompt was written into the manifest. */
    prompt?: string
    judge_rubric?: string | null
    notes?: string | null
}

/** One graded attempt, straight out of the ledger the runner appends to. */
export interface LedgerRow {
    /** Which run this attempt came from — the directory its answer and patch live in. */
    run_id: string
    case: string
    arm: string
    arm_label?: string
    rep: number
    passed: boolean | null
    void: boolean
    void_reason: string | null
    error: string | null
    hallucinated?: boolean | null
    judge_pending?: boolean
    judge_score?: number | null
    verdict_reason?: string | null
    checks?: { type: string; passed: boolean; detail?: string }[]
    /** Ordered, as the agent made them. Absent in runs recorded before it was kept. */
    tools?: {
        short_name: string
        server: string | null
        skill?: string | null
        input?: string
        output_bytes?: number
        context_tokens?: number | null
        step_calls?: number
        failed?: boolean
    }[]
    calls_file?: string | null
    context_tokens?: number
    skill_calls?: number
    skills_used?: string[]
    /** Workspace paths the agent itself changed. */
    workspace_changes?: string[]
    /** The patch of those changes, beside the answers in the run directory. */
    diff_file?: string | null
    turns?: number
    duration_ms?: number
    input_tokens?: number
    output_tokens?: number
    total_input_tokens?: number
    cost_usd?: number
    mcp_calls?: number
    response_file?: string | null
}

export interface RunManifest {
    reps?: number
    suite?: { name: string; partial: boolean; description?: string | null }
    cases?: ManifestCase[]
    fingerprint?: Fingerprint
    subjects?: Record<string, ManifestSubject>
    models?: Record<string, ManifestModel>
    judge?: ManifestJudge
    targets?: Record<string, ManifestTarget>
    /** The world the questions are asked about, per fixture. Absent in runs recorded before it was named. */
    fixtures?: Record<string, string>
    harness_versions?: Record<string, string>
    harness_policy?: Record<string, HarnessPolicy>
    host?: { php?: string; os?: string; hostname?: string | null }
    /** Every machine behind a suite result; a single run has just its own. */
    hosts?: string[]
    [key: string]: unknown
}

/** One submission behind a suite result: who recorded it, and what it covered. */
export interface Contributor {
    run_id: string
    label: string
    started_at: string
    host: string | null
    harnesses: string[]
    models: string[]
    provisions: string[]
    subjects: string[]
}

export interface RunSummary {
    /** Null for a suite result: it belongs to no single submission. */
    run_id: string | null
    started_at: string
    label: string
    manifest: RunManifest
    totals: {
        rows: number
        measured: number
        void: number
        errored: number
        judge_pending: number
        /** Questions the arms were asked and hold no verdict on, summed over the arms. */
        ungraded: number
        cost_usd: number
    }
    arms: ArmSummary[]
    cases: CaseSummary[]
    tools: ToolSummary[]
    void_runs: { case: string; arm: string; rep: number; reason: string }[]
    context_tax?: { measured_at: string; measurements: TaxMeasurement[] }
    baseline?: { run_id: string; is_self: boolean }
    submissions?: Contributor[]
}

/**
 * A suite: one set of questions, one fixture, one target — and every submission
 * that answered it.
 *
 * `problems` is why submissions that share a fingerprint still cannot be
 * merged: two of them meaning different things by the same model or subject
 * name. Such a suite is listed without a result rather than hidden, because it
 * is the one a reviewer has to act on.
 */
export interface SuiteEntry {
    digest: string
    /** Null for submissions recorded before suites were named. */
    name: string | null
    targets: string[]
    case_count: number
    parts: Record<string, string>
    run_ids: string[]
    problems: string[]
    summary_url: string | null
}

export interface IndexEntry {
    run_id: string
    started_at: string
    label: string
    totals: RunSummary['totals']
    harnesses: string[]
    models: string[]
    provisions: string[]
    targets: string[]
    case_count: number
    arms: Pick<
        ArmSummary,
        | 'id'
        | 'label'
        | 'harness'
        | 'model'
        | 'provision'
        | 'target'
        | 'is_control'
        | 'success_rate'
        | 'hallucination_rate'
        | 'median_cost_usd'
        | 'cost_per_success'
        | 'median_input_tokens'
        | 'runs'
        | 'cases_graded'
        | 'cases_expected'
        | 'complete'
    >[]
    mcp_servers: Record<string, { revision: string | null; command?: string[] }>
    fingerprint?: Fingerprint
    summary_url: string
}

export interface RunIndex {
    generated_at: string
    baseline: { run_id: string; pinned_at: string; note: string } | null
    suites?: SuiteEntry[]
    runs: IndexEntry[]
}
