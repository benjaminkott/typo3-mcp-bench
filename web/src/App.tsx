import { useEffect, useState } from 'react'
import { loadIndex, loadRun } from './api'
import type { RunIndex, RunSummary } from './types'
import { ArmTable } from './components/ArmTable'
import { CaseMatrix } from './components/CaseMatrix'
import { RunList } from './components/RunList'
import { TaxPanel } from './components/TaxPanel'
import { Timeline } from './components/Timeline'
import { ToolLedger } from './components/ToolLedger'
import { percent, timestamp, usd } from './format'

type View = { kind: 'overview' } | { kind: 'run'; runId: string }

/**
 * An empty runs directory is the normal first state, not a fault, and the
 * status code is the only thing that distinguishes it from a real failure.
 * Saying which command produces the file saves the reader a trip to the README.
 */
function explainIndexFailure(error: Error): string {
    return error.message.includes('404')
        ? 'No results index yet. Run a sweep, then `bench web:export` — or `bench serve`, which writes it first.'
        : `Could not load the run index: ${error.message}`
}

function explainRunFailure(runId: string, error: Error): string {
    return error.message.includes('404')
        ? `No summary for ${runId}. It may predate the summary format — \`bench web:export --rebuild\` regenerates them.`
        : `Could not load ${runId}: ${error.message}`
}

function readHash(): View {
    const hash = window.location.hash.replace(/^#\/?/, '')
    return hash.startsWith('run/') ? { kind: 'run', runId: decodeURIComponent(hash.slice(4)) } : { kind: 'overview' }
}

export function App() {
    const [view, setView] = useState<View>(readHash)
    const [index, setIndex] = useState<RunIndex | null>(null)
    const [run, setRun] = useState<RunSummary | null>(null)
    const [baseline, setBaseline] = useState<RunSummary | null>(null)
    const [error, setError] = useState<string | null>(null)

    useEffect(() => {
        const onHashChange = () => setView(readHash())
        window.addEventListener('hashchange', onHashChange)
        return () => window.removeEventListener('hashchange', onHashChange)
    }, [])

    useEffect(() => {
        let cancelled = false
        setError(null)
        loadIndex().then(
            (loaded) => !cancelled && setIndex(loaded),
            (e: Error) => !cancelled && setError(explainIndexFailure(e)),
        )
        return () => {
            cancelled = true
        }
    }, [])

    // Cancelled on navigation rather than merely ignored: clicking through
    // three runs quickly can otherwise land the first response last and show a
    // run the address bar does not name.
    useEffect(() => {
        if (view.kind !== 'run') {
            setRun(null)
            setError(null)
            return
        }
        let cancelled = false
        setRun(null)
        setError(null)
        loadRun(view.runId).then(
            (loaded) => !cancelled && setRun(loaded),
            (e: Error) => !cancelled && setError(explainRunFailure(view.runId, e)),
        )
        return () => {
            cancelled = true
        }
    }, [view])

    // The pinned baseline is loaded alongside, so a run can be read against the
    // reference point rather than only against its own control arm.
    useEffect(() => {
        const baselineId = index?.baseline?.run_id
        if (!baselineId || (view.kind === 'run' && view.runId === baselineId)) {
            setBaseline(null)
            return
        }
        loadRun(baselineId).then(setBaseline).catch(() => setBaseline(null))
    }, [index, view])

    const navigate = (runId: string) => {
        window.location.hash = `#/run/${encodeURIComponent(runId)}`
    }

    return (
        <div className="app">
            <header>
                <a href="#/" className="brand">
                    typo3-mcp-bench
                </a>
                <nav>
                    {index && (
                        <span className="muted">
                            {index.runs.length} run{index.runs.length === 1 ? '' : 's'}
                            {index.baseline && ` · baseline ${index.baseline.run_id}`}
                        </span>
                    )}
                </nav>
            </header>

            {error && <div className="error">{error}</div>}

            {view.kind === 'overview' && index && <Overview index={index} onSelect={navigate} />}
            {view.kind === 'run' && run && <RunView run={run} baseline={baseline} />}
            {view.kind === 'run' && !run && !error && <p className="empty">Loading {view.runId}…</p>}
        </div>
    )
}

function Overview({ index, onSelect }: { index: RunIndex; onSelect: (runId: string) => void }) {
    return (
        <main>
            <section>
                <h2>Success over time</h2>
                <Timeline runs={index.runs} onSelect={onSelect} />
            </section>
            <section>
                <h2>Runs</h2>
                <RunList index={index} onSelect={onSelect} />
            </section>
        </main>
    )
}

function RunView({ run, baseline }: { run: RunSummary; baseline: RunSummary | null }) {
    const arms = [...run.arms].sort((a, b) => Number(b.is_control) - Number(a.is_control) || a.id.localeCompare(b.id))

    return (
        <main>
            <section className="run-header">
                <h1>{run.label || run.run_id}</h1>
                <p className="muted">
                    {timestamp(run.started_at)} · {run.run_id}
                </p>
                <ul className="stats">
                    <li>
                        <span className="stat-value">{run.totals.rows}</span>
                        <span className="stat-label">rows</span>
                    </li>
                    <li>
                        <span className="stat-value">{run.totals.void}</span>
                        <span className="stat-label">void</span>
                    </li>
                    <li>
                        <span className="stat-value">{run.totals.errored}</span>
                        <span className="stat-label">errored</span>
                    </li>
                    <li>
                        <span className="stat-value">{run.totals.judge_pending}</span>
                        <span className="stat-label">awaiting judge</span>
                    </li>
                    <li>
                        <span className="stat-value">{usd(run.totals.cost_usd)}</span>
                        <span className="stat-label">total cost</span>
                    </li>
                </ul>
            </section>

            <section>
                <h2>Claim table</h2>
                <ArmTable arms={arms} />
            </section>

            {baseline && (
                <section>
                    <h2>Against the baseline</h2>
                    <BaselineDelta run={run} baseline={baseline} />
                </section>
            )}

            <section>
                <h2>Per case</h2>
                <CaseMatrix cases={run.cases} arms={arms} />
            </section>

            <section>
                <h2>Tool ledger</h2>
                <ToolLedger run={run} />
            </section>

            <section>
                <h2>Context tax</h2>
                <TaxPanel run={run} />
            </section>

            {run.void_runs.length > 0 && (
                <section>
                    <h2>Void runs</h2>
                    <p className="note">Excluded from every rate above — a voided run is not a data point.</p>
                    <ul className="voids">
                        {run.void_runs.map((entry, i) => (
                            <li key={i}>
                                <code>
                                    {entry.case} · {entry.arm} · rep {entry.rep}
                                </code>{' '}
                                {entry.reason}
                            </li>
                        ))}
                    </ul>
                </section>
            )}
        </main>
    )
}

/**
 * Same arm id, two points in time. Arms that exist in only one of the runs are
 * left out rather than compared against nothing.
 */
function BaselineDelta({ run, baseline }: { run: RunSummary; baseline: RunSummary }) {
    const before = new Map(baseline.arms.map((arm) => [arm.id, arm]))
    const rows = run.arms.filter((arm) => before.has(arm.id))

    if (rows.length === 0) {
        return <p className="empty">No arm in this run also exists in the baseline run.</p>
    }

    return (
        <div className="scroll">
            <table>
                <thead>
                    <tr>
                        <th>Arm</th>
                        <th className="num">Baseline</th>
                        <th className="num">Now</th>
                        <th className="num">Change</th>
                        <th className="num">Cost then</th>
                        <th className="num">Cost now</th>
                    </tr>
                </thead>
                <tbody>
                    {rows.map((arm) => {
                        const previous = before.get(arm.id)!
                        const change =
                            arm.success_rate !== null && previous.success_rate !== null
                                ? arm.success_rate - previous.success_rate
                                : null
                        return (
                            <tr key={arm.id}>
                                <td>
                                    <div className="arm-name">{arm.provision}</div>
                                    <div className="arm-meta">{arm.id}</div>
                                </td>
                                <td className="num muted">{percent(previous.success_rate)}</td>
                                <td className="num strong">{percent(arm.success_rate)}</td>
                                <td className={`num tone-${change === null ? 'flat' : change > 0 ? 'up' : change < 0 ? 'down' : 'flat'}`}>
                                    {change === null ? '—' : `${change > 0 ? '+' : ''}${(change * 100).toFixed(0)} pp`}
                                </td>
                                <td className="num muted">{usd(previous.median_cost_usd)}</td>
                                <td className="num">{usd(arm.median_cost_usd)}</td>
                            </tr>
                        )
                    })}
                </tbody>
            </table>
        </div>
    )
}
