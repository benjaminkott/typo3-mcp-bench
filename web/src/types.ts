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
    success_rate: number | null
    hallucination_rate: number | null
    median_cost_usd: number
    total_cost_usd: number
    cost_per_success: number | null
    median_turns: number
    median_duration_ms: number
    median_input_tokens: number
    median_output_tokens: number
    mcp_calls: number
    tool_output_bytes: number
    families: Record<string, FamilyMetrics>
    delta_vs_control: Delta | null
}

export interface FamilyMetrics {
    runs: number
    graded: number
    passed: number
    success_rate: number | null
    hallucination_rate: number | null
    median_cost_usd: number
    cost_per_success: number | null
    median_turns: number
    median_input_tokens: number
}

export interface Delta {
    control_arm: string
    success_rate: number | null
    hallucination_rate: number | null
    median_cost_usd: number | null
    median_turns: number | null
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
    calls: number
    failed_calls: number
    output_bytes: number
    mean_output_bytes: number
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

export interface RunSummary {
    run_id: string
    started_at: string
    label: string
    manifest: Record<string, unknown>
    totals: {
        rows: number
        measured: number
        void: number
        errored: number
        judge_pending: number
        cost_usd: number
    }
    arms: ArmSummary[]
    cases: CaseSummary[]
    tools: ToolSummary[]
    void_runs: { case: string; arm: string; rep: number; reason: string }[]
    context_tax?: { measured_at: string; measurements: TaxMeasurement[] }
    baseline?: { run_id: string; is_self: boolean }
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
    >[]
    mcp_servers: Record<string, { revision: string | null; command?: string[] }>
    summary_url: string
}

export interface RunIndex {
    generated_at: string
    baseline: { run_id: string; pinned_at: string; note: string } | null
    runs: IndexEntry[]
}
