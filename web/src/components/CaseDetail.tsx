import { useEffect, useState } from 'react'
import { getText, loadLedger } from '../api'
import type { LedgerRow, RunSummary } from '../types'
import { bytes, duration, tokens, usd } from '../format'

/**
 * One case, as it actually went: what was asked, what was true, what came back.
 *
 * Every other view is a rate, and a rate cannot distinguish a wrong agent from
 * a wrong check. That distinction is the one this benchmark most needs a human
 * to make, because a check that demands a string the prompt never asked for
 * fails the arm that answered the question well — and it fails it quietly, in a
 * number somebody else will act on.
 *
 * Read out of the run directory rather than a summary: the answers, the ground
 * truth the target produced, and the ledger line with the check that decided
 * it. A summary keeps the verdict and throws away the reason.
 */
export function CaseDetail({
    run,
    runId,
    caseId,
    onBack,
}: {
    run: RunSummary
    runId: string
    caseId: string
    onBack: () => void
}) {
    const [rows, setRows] = useState<LedgerRow[] | null>(null)
    const [oracle, setOracle] = useState<string | null>(null)
    const [error, setError] = useState<string | null>(null)

    useEffect(() => {
        let cancelled = false
        setRows(null)
        setError(null)
        loadLedger(runId).then(
            (loaded) => !cancelled && setRows(loaded.filter((row) => row.case === caseId)),
            (e: Error) => !cancelled && setError(e.message),
        )
        // A missing oracle is normal — a case whose truth is a rubric produces
        // none — so it never becomes an error.
        getText(`${runId}/oracles/${caseId}.txt`).then(
            (text) => !cancelled && setOracle(text),
            () => !cancelled && setOracle(null),
        )

        return () => {
            cancelled = true
        }
    }, [runId, caseId])

    const summary = run.cases.find((entry) => entry.id === caseId)
    const manifestCase = (run.manifest.cases ?? []).find((entry) => entry.id === caseId)

    return (
        <main>
            <section className="run-header">
                <p className="muted">
                    <button type="button" className="row-link" onClick={onBack}>
                        ← {run.label || runId}
                    </button>
                </p>
                <h1>{summary?.title ?? caseId}</h1>
                <p className="muted">
                    <span className="mono">{caseId}</span> · {summary?.family ?? 'case'}
                    {manifestCase?.has_trap ? ' · carries a trap' : ''}
                </p>
            </section>

            <section>
                <h2>The question</h2>
                {manifestCase?.prompt ? (
                    <pre className="transcript">{manifestCase.prompt.trim()}</pre>
                ) : (
                    <p className="empty">
                        This run was recorded before prompts were written into the manifest. The wording is in{' '}
                        <code>cases/{summary?.family ?? '…'}/{caseId}.yaml</code> at the commit it ran against.
                    </p>
                )}
                {manifestCase?.notes && <p className="note">{manifestCase.notes.trim()}</p>}
            </section>

            {oracle !== null && oracle.trim() !== '' && (
                <section>
                    <h2>Ground truth</h2>
                    <p className="section-lead">
                        Produced by the target itself before the agent ran, never by an assistant.
                    </p>
                    <pre className="transcript">{oracle.trim()}</pre>
                </section>
            )}

            {manifestCase?.judge_rubric && (
                <section>
                    <h2>Rubric the judge applied</h2>
                    <pre className="transcript">{manifestCase.judge_rubric.trim()}</pre>
                </section>
            )}

            <section>
                <h2>Answers</h2>
                {error && <p className="error">Could not read the ledger: {error}</p>}
                {rows === null && !error && <p className="empty">Reading the ledger…</p>}
                {rows?.length === 0 && <p className="empty">No arm ran this case in this run.</p>}
                {rows?.map((row) => (
                    <Attempt key={`${row.arm}-${row.rep}`} row={row} runId={runId} />
                ))}
            </section>
        </main>
    )
}

function Attempt({ row, runId }: { row: LedgerRow; runId: string }) {
    const [answer, setAnswer] = useState<string | null>(null)
    const [failed, setFailed] = useState(false)

    useEffect(() => {
        if (!row.response_file) {
            return
        }
        let cancelled = false
        getText(`${runId}/responses/${row.response_file}`).then(
            (text) => !cancelled && setAnswer(text),
            () => !cancelled && setFailed(true),
        )

        return () => {
            cancelled = true
        }
    }, [runId, row.response_file])

    return (
        <article className="attempt">
            <header className="attempt-head">
                <div>
                    <span className="arm-name">{row.arm_label || row.arm}</span>
                    <span className="arm-meta">
                        {row.arm} · rep {row.rep}
                    </span>
                </div>
                <span className={`verdict verdict-${verdict(row)}`}>{verdict(row)}</span>
            </header>

            <p className="muted attempt-cost">
                {row.turns ?? 0} turns · {duration(row.duration_ms ?? 0)} · {usd(row.cost_usd ?? 0)} ·{' '}
                {tokens(row.total_input_tokens ?? row.input_tokens ?? 0)} in /{' '}
                {tokens(row.output_tokens ?? 0)} out · {row.mcp_calls ?? 0} MCP calls
            </p>

            {row.void && <p className="note">Void: {row.void_reason ?? 'no reason recorded'}. Excluded from every rate.</p>}
            {row.error && <p className="note">Error: {row.error}</p>}

            {(row.checks ?? []).length > 0 && (
                <ul className="checks">
                    {(row.checks ?? []).map((check, i) => (
                        <li key={i} className={check.passed ? 'check-pass' : 'check-fail'}>
                            <span className="check-type">{check.type}</span>
                            {check.detail && <pre>{check.detail.trim()}</pre>}
                        </li>
                    ))}
                </ul>
            )}

            {(row.workspace_changes ?? []).length > 0 && (
                <div className="did">
                    <h4>What it changed</h4>
                    <ul className="changed">
                        {(row.workspace_changes ?? []).map((path) => (
                            <li key={path} className="mono">
                                {path}
                            </li>
                        ))}
                    </ul>
                </div>
            )}

            {(row.tools ?? []).length > 0 && (
                <div className="did">
                    <h4>What it did</h4>
                    {/* In order. A response says what an agent claims to have done;
                        this is the sequence it actually ran, and for a case that
                        passed for the wrong reason it is the only place that shows. */}
                    <ol className="steps">
                        {(row.tools ?? []).map((tool, i) => (
                            <li key={i} className={tool.failed ? 'step-failed' : undefined}>
                                <span className={tool.server ? 'step-name is-mcp' : 'step-name'}>
                                    {tool.short_name}
                                </span>
                                {tool.input && <code className="step-input">{tool.input}</code>}
                                <span className="step-size">{bytes(tool.output_bytes ?? 0)}</span>
                            </li>
                        ))}
                    </ol>
                </div>
            )}

            {row.verdict_reason && (
                <p className="note">
                    Judge{typeof row.judge_score === 'number' ? ` (${row.judge_score.toFixed(2)})` : ''}:{' '}
                    {row.verdict_reason}
                </p>
            )}

            {answer !== null && <pre className="transcript">{answer.trim()}</pre>}
            {failed && <p className="empty">The answer file for this attempt is not in the run directory.</p>}
        </article>
    )
}

function verdict(row: LedgerRow): 'void' | 'pending' | 'pass' | 'fail' {
    if (row.void) {
        return 'void'
    }
    if (row.judge_pending) {
        return 'pending'
    }

    return row.passed ? 'pass' : 'fail'
}
