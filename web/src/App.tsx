import { useEffect, useState } from 'react'
import { loadIndex, loadPool, loadRun } from './api'
import type { RunIndex, RunSummary } from './types'
import { ArmTable } from './components/ArmTable'
import { CaseDetail } from './components/CaseDetail'
import { CaseMatrix } from './components/CaseMatrix'
import { Contributors } from './components/Contributors'
import { PoolList } from './components/PoolList'
import { RunList } from './components/RunList'
import { TaxPanel } from './components/TaxPanel'
import { Timeline } from './components/Timeline'
import { Provenance } from './components/Provenance'
import { ToolLedger } from './components/ToolLedger'
import { percent, timestamp, usd } from './format'

type View =
    | { kind: 'overview' }
    | { kind: 'run'; runId: string }
    | { kind: 'case'; runId: string; caseId: string }
    | { kind: 'pool'; digest: string }
    | { kind: 'poolCase'; digest: string; caseId: string }

type Failure = { scope: 'index' | 'run' | 'pool'; runId?: string; message: string; missing: boolean }

function failure(scope: 'index' | 'run' | 'pool', error: Error, runId?: string): Failure {
    return { scope, runId, message: error.message, missing: error.message.includes('404') }
}

/**
 * A missing file is almost never a broken app, and which normal situation it is
 * depends on what else loaded.
 *
 * The most common one is a run that has been deleted while its id is still in
 * the address bar — a bookmark, a browser restoring the last hash, or an index
 * regenerated after a directory was removed. Blaming the summary format there
 * sends the reader after a problem they do not have.
 */
function Failed({ failure, index }: { failure: Failure; index: RunIndex | null }) {
    const known = failure.runId !== undefined && index?.runs.some((run) => run.run_id === failure.runId)

    if (failure.scope === 'pool') {
        return (
            <div className="error">
                {failure.message} <a href="#/">Back to all runs</a>
            </div>
        )
    }

    if (failure.scope === 'index') {
        return (
            <div className="error">
                {failure.missing
                    ? 'No results index yet. Run a sweep, then `bench web:export` — or `bench serve`, which writes it first.'
                    : `Could not load the run index: ${failure.message}`}
            </div>
        )
    }

    return (
        <div className="error">
            {!failure.missing
                ? `Could not load ${failure.runId}: ${failure.message}`
                : known
                  ? `${failure.runId} is listed but has no summary. \`bench web:export --rebuild\` writes one from its ledger.`
                  : `No run called ${failure.runId}. It may have been removed since this link was made.`}{' '}
            <a href="#/">Back to all runs</a>
        </div>
    )
}

function readHash(): View {
    const hash = window.location.hash.replace(/^#\/?/, '')
    if (hash.startsWith('run/')) {
        // run/<id> and run/<id>/case/<caseId>. Run ids and case ids never
        // contain a slash, so splitting is enough and there is no router.
        const [runId, section, caseId] = hash.slice(4).split('/').map(decodeURIComponent)
        return section === 'case' && caseId
            ? { kind: 'case', runId, caseId }
            : { kind: 'run', runId }
    }
    if (hash.startsWith('pool/')) {
        const [digest, section, caseId] = hash.slice(5).split('/').map(decodeURIComponent)
        return section === 'case' && caseId
            ? { kind: 'poolCase', digest, caseId }
            : { kind: 'pool', digest }
    }
    return { kind: 'overview' }
}

export function App() {
    const [view, setView] = useState<View>(readHash)
    const [index, setIndex] = useState<RunIndex | null>(null)
    const [run, setRun] = useState<RunSummary | null>(null)
    const [pool, setPool] = useState<RunSummary | null>(null)
    const [baseline, setBaseline] = useState<RunSummary | null>(null)
    const [error, setError] = useState<Failure | null>(null)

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
            (e: Error) => !cancelled && setError(failure('index', e)),
        )
        return () => {
            cancelled = true
        }
    }, [])

    // Cancelled on navigation rather than merely ignored: clicking through
    // three runs quickly can otherwise land the first response last and show a
    // run the address bar does not name.
    useEffect(() => {
        if (view.kind !== 'run' && view.kind !== 'case') {
            setRun(null)
            setError(null)
            return
        }
        let cancelled = false
        setRun(null)
        setError(null)
        loadRun(view.runId).then(
            (loaded) => !cancelled && setRun(loaded),
            (e: Error) => !cancelled && setError(failure('run', e, view.runId)),
        )
        return () => {
            cancelled = true
        }
    }, [view])

    // Depends on the index, because a pool is addressed by its digest and the
    // index is what maps that to a file.
    useEffect(() => {
        if (view.kind !== 'pool' && view.kind !== 'poolCase') {
            setPool(null)
            return
        }
        if (index === null) {
            return
        }
        const entry = index.pools?.find((candidate) => candidate.digest === view.digest)
        if (!entry?.summary_url) {
            setError({
                scope: 'pool',
                message: entry
                    ? 'This pool cannot be merged — see the reason on the overview.'
                    : `No pool called ${view.digest}.`,
                missing: entry === undefined,
            })
            return
        }
        let cancelled = false
        setPool(null)
        setError(null)
        loadPool(entry.summary_url).then(
            (loaded) => !cancelled && setPool(loaded),
            (e: Error) => !cancelled && setError(failure('pool', e)),
        )
        return () => {
            cancelled = true
        }
    }, [view, index])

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

    const navigatePool = (digest: string) => {
        window.location.hash = `#/pool/${encodeURIComponent(digest)}`
    }

    const navigateCase = (runId: string, caseId: string) => {
        window.location.hash = `#/run/${encodeURIComponent(runId)}/case/${encodeURIComponent(caseId)}`
    }

    const navigatePoolCase = (digest: string, caseId: string) => {
        window.location.hash = `#/pool/${encodeURIComponent(digest)}/case/${encodeURIComponent(caseId)}`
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

            {error && <Failed failure={error} index={index} />}

            {view.kind === 'overview' && index && (
                <Overview index={index} onSelect={navigate} onSelectPool={navigatePool} />
            )}
            {view.kind === 'run' && run && (
                <RunView run={run} baseline={baseline} onSelectCase={(caseId) => navigateCase(view.runId, caseId)} />
            )}
            {view.kind === 'run' && !run && !error && <p className="empty">Loading {view.runId}…</p>}
            {view.kind === 'case' && run && (
                <CaseDetail
                    summary={run}
                    runIds={[view.runId]}
                    caseId={view.caseId}
                    backLabel={run.label || view.runId}
                    onBack={() => navigate(view.runId)}
                />
            )}
            {view.kind === 'case' && !run && !error && <p className="empty">Loading {view.runId}…</p>}
            {view.kind === 'pool' && pool && (
                <PoolView
                    pool={pool}
                    digest={view.digest}
                    onSelect={navigate}
                    onSelectCase={(caseId) => navigatePoolCase(view.digest, caseId)}
                />
            )}
            {view.kind === 'pool' && !pool && !error && <p className="empty">Merging {view.digest}…</p>}
            {view.kind === 'poolCase' && pool && (
                <CaseDetail
                    summary={pool}
                    runIds={(pool.pooled_from ?? []).map((entry) => entry.run_id)}
                    caseId={view.caseId}
                    backLabel={`pooled results ${view.digest}`}
                    onBack={() => navigatePool(view.digest)}
                />
            )}
            {view.kind === 'poolCase' && !pool && !error && <p className="empty">Merging {view.digest}…</p>}
        </div>
    )
}

function Overview({
    index,
    onSelect,
    onSelectPool,
}: {
    index: RunIndex
    onSelect: (runId: string) => void
    onSelectPool: (digest: string) => void
}) {
    return (
        <main>
            <section>
                <h2>Pooled results</h2>
                <p className="section-lead">
                    Every run that measured the same cases against the same fixture and target, merged into one
                    table. This is the answer the suite gives; a single run is one contributor's share of it.
                </p>
                <PoolList index={index} onSelect={onSelectPool} />
            </section>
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

function RunView({
    run,
    baseline,
    onSelectCase,
}: {
    run: RunSummary
    baseline: RunSummary | null
    onSelectCase: (caseId: string) => void
}) {
    const arms = [...run.arms].sort((a, b) => Number(b.is_control) - Number(a.is_control) || a.id.localeCompare(b.id))
    const planned = typeof run.manifest.planned_runs === 'number' ? run.manifest.planned_runs : null

    return (
        <main>
            <section className="run-header">
                <h1>{run.label || run.run_id}</h1>
                <p className="muted">
                    {timestamp(run.started_at)} · {run.run_id}
                </p>
                <ul className="stats">
                    <li>
                        {/* A sweep writes its summary after every row, so a page opened
                            while one is running is a partial record. Showing the planned
                            total is what separates "this arm did badly" from "this arm
                            has not run yet". */}
                        <span className="stat-value">
                            {run.totals.rows}
                            {planned !== null && run.totals.rows < planned && (
                                <span className="stat-of"> / {planned}</span>
                            )}
                        </span>
                        <span className="stat-label">
                            {planned !== null && run.totals.rows < planned ? 'rows so far' : 'rows'}
                        </span>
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
                <Provisional run={run} planned={planned} />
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
                <p className="section-lead">
                    Open a case to read what was asked, what was true, and what each arm answered.
                </p>
                <CaseMatrix cases={run.cases} arms={arms} onSelect={onSelectCase} />
            </section>

            <section>
                <h2>Tool ledger</h2>
                <ToolLedger run={run} />
            </section>

            <section>
                <h2>Context tax</h2>
                <TaxPanel run={run} />
            </section>

            <section>
                <h2>Provenance</h2>
                <p className="section-lead">
                    What produced these numbers. Read this before comparing them with anyone else's.
                </p>
                <Provenance manifest={run.manifest} arms={run.arms} />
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
 * A pooled table: several submissions, one answer.
 *
 * Deliberately the same components as a single run, because it is the same
 * question asked of more rows. What it adds is who the rows came from — a
 * pooled arm can rest on one submission, and the table cannot say so on its
 * own.
 *
 * There is no baseline delta here. A pinned baseline is a run, and comparing a
 * pool against one of its own members would put the same rows on both sides.
 */
function PoolView({
    pool,
    digest,
    onSelect,
    onSelectCase,
}: {
    pool: RunSummary
    digest: string
    onSelect: (runId: string) => void
    onSelectCase: (caseId: string) => void
}) {
    const arms = [...pool.arms].sort((a, b) => Number(b.is_control) - Number(a.is_control) || a.id.localeCompare(b.id))
    const contributors = pool.pooled_from ?? []

    return (
        <main>
            <section className="run-header">
                <h1>Pooled results</h1>
                <p className="muted">
                    {contributors.length} run{contributors.length === 1 ? '' : 's'} · fingerprint{' '}
                    <span className="mono">{digest}</span>
                </p>
                <ul className="stats">
                    <li>
                        <span className="stat-value">{pool.totals.rows}</span>
                        <span className="stat-label">rows</span>
                    </li>
                    <li>
                        <span className="stat-value">{arms.length}</span>
                        <span className="stat-label">arms</span>
                    </li>
                    <li>
                        <span className="stat-value">{pool.totals.void}</span>
                        <span className="stat-label">void</span>
                    </li>
                    <li>
                        <span className="stat-value">{pool.totals.judge_pending}</span>
                        <span className="stat-label">awaiting judge</span>
                    </li>
                    <li>
                        <span className="stat-value">{usd(pool.totals.cost_usd)}</span>
                        <span className="stat-label">total cost</span>
                    </li>
                </ul>
            </section>

            <section>
                <h2>Claim table</h2>
                <Provisional run={pool} planned={null} />
                <ArmTable arms={arms} />
            </section>

            <section>
                <h2>Contributed by</h2>
                <Contributors contributors={contributors} onSelect={onSelect} />
            </section>

            <section>
                <h2>Per case</h2>
                <p className="section-lead">
                    Open a case to read every submission's attempt at it side by side.
                </p>
                <CaseMatrix cases={pool.cases} arms={arms} onSelect={onSelectCase} />
            </section>

            <section>
                <h2>Tool ledger</h2>
                <ToolLedger run={pool} />
            </section>

            <section>
                <h2>Provenance</h2>
                <p className="section-lead">
                    Taken from the most recent run in the pool. Every run here agrees on the fingerprint, and
                    the export refuses to merge runs that disagree about what a model or a subject name means.
                </p>
                <Provenance manifest={pool.manifest} arms={arms} />
            </section>
        </main>
    )
}

/**
 * Why the numbers below are not the final ones.
 *
 * A rate is computed over graded rows, so a sweep still running and a run whose
 * judge has not been called both produce a headline percentage over a fraction
 * of the work — and neither says so anywhere. An arm that looks worse than
 * another because its rows have not been graded yet is the kind of wrong number
 * that gets acted on.
 */
function Provisional({ run, planned }: { run: RunSummary; planned: number | null }) {
    const missing = planned !== null ? planned - run.totals.rows : 0
    const pending = run.totals.judge_pending
    if (missing <= 0 && pending <= 0) {
        return null
    }

    return (
        <p className="note">
            <strong>Provisional.</strong>{' '}
            {missing > 0 && `${missing} of ${planned} planned rows have not run yet. `}
            {pending > 0 && (
                <>
                    {pending} recorded {pending === 1 ? 'row is' : 'rows are'} still awaiting the judge and
                    left out of every rate below — <code>bench judge</code> grades them.
                </>
            )}
        </p>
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
