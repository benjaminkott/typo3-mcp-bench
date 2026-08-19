import { useEffect, useState } from 'react'
import { invalidate, loadIndex, loadRun, loadSuite } from './api'
import type { RunIndex, RunSummary } from './types'
import { ArmTable } from './components/ArmTable'
import { CaseDetail } from './components/CaseDetail'
import { CaseMatrix } from './components/CaseMatrix'
import { Contributors } from './components/Contributors'
import { SuiteList } from './components/SuiteList'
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
    | { kind: 'suite'; digest: string }
    | { kind: 'suiteCase'; digest: string; caseId: string }

type Failure = { scope: 'index' | 'run' | 'suite'; runId?: string; message: string; missing: boolean }

function failure(scope: 'index' | 'run' | 'suite', error: Error, runId?: string): Failure {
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

    if (failure.scope === 'suite') {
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
    if (hash.startsWith('suite/')) {
        const [digest, section, caseId] = hash.slice(6).split('/').map(decodeURIComponent)
        return section === 'case' && caseId
            ? { kind: 'suiteCase', digest, caseId }
            : { kind: 'suite', digest }
    }
    return { kind: 'overview' }
}

export function App() {
    const [view, setView] = useState<View>(readHash)
    const [index, setIndex] = useState<RunIndex | null>(null)
    const [run, setRun] = useState<RunSummary | null>(null)
    const [suite, setSuite] = useState<RunSummary | null>(null)
    const [baseline, setBaseline] = useState<RunSummary | null>(null)
    const [error, setError] = useState<Failure | null>(null)
    // Bumped to re-run every load. A sweep writes while the page is open, so a
    // reader who looks away and back should see what is on disk, not what was.
    const [generation, setGeneration] = useState(0)

    useEffect(() => {
        const onHashChange = () => setView(readHash())
        window.addEventListener('hashchange', onHashChange)
        return () => window.removeEventListener('hashchange', onHashChange)
    }, [])

    useEffect(() => {
        const onVisible = () => {
            if (document.visibilityState === 'visible') {
                invalidate()
                setGeneration((n) => n + 1)
            }
        }
        document.addEventListener('visibilitychange', onVisible)
        window.addEventListener('focus', onVisible)
        return () => {
            document.removeEventListener('visibilitychange', onVisible)
            window.removeEventListener('focus', onVisible)
        }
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
    }, [generation])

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
        // A reload of the run already on screen leaves it on screen. Clearing
        // first unmounts the view for as long as the fetch takes, which closes
        // every fold the reader opened and puts the page back at the top — and
        // a reload fires whenever the window regains focus, so on a case page
        // read beside an editor that is a jump per click. Only a different run
        // blanks it, where keeping the old one would misname what is shown.
        setRun((current) => (current?.run_id === view.runId ? current : null))
        setError(null)
        loadRun(view.runId).then(
            (loaded) => !cancelled && setRun(loaded),
            (e: Error) => !cancelled && setError(failure('run', e, view.runId)),
        )
        return () => {
            cancelled = true
        }
    }, [view, generation])

    // Depends on the index, because a suite is addressed by its digest and the
    // index is what maps that to a file.
    useEffect(() => {
        if (view.kind !== 'suite' && view.kind !== 'suiteCase') {
            setSuite(null)
            return
        }
        if (index === null) {
            return
        }
        const entry = index.suites?.find((candidate) => candidate.digest === view.digest)
        if (!entry?.summary_url) {
            setError({
                scope: 'suite',
                message: entry
                    ? 'This suite cannot be merged — see the reason on the overview.'
                    : `No suite called ${view.digest}.`,
                missing: entry === undefined,
            })
            return
        }
        let cancelled = false
        // Held across a reload for the same reason as a run above.
        setSuite((current) =>
            current?.manifest.fingerprint?.digest === view.digest ? current : null,
        )
        setError(null)
        loadSuite(entry.summary_url).then(
            (loaded) => !cancelled && setSuite(loaded),
            (e: Error) => !cancelled && setError(failure('suite', e)),
        )
        return () => {
            cancelled = true
        }
    }, [view, index, generation])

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

    const navigateSuite = (digest: string) => {
        window.location.hash = `#/suite/${encodeURIComponent(digest)}`
    }

    const navigateCase = (runId: string, caseId: string) => {
        window.location.hash = `#/run/${encodeURIComponent(runId)}/case/${encodeURIComponent(caseId)}`
    }

    const navigateSuiteCase = (digest: string, caseId: string) => {
        window.location.hash = `#/suite/${encodeURIComponent(digest)}/case/${encodeURIComponent(caseId)}`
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
                <Overview index={index} onSelect={navigate} onSelectSuite={navigateSuite} />
            )}
            {view.kind === 'run' && run && (
                <RunView run={run} baseline={baseline} onSelectCase={(caseId) => navigateCase(view.runId, caseId)} />
            )}
            {view.kind === 'run' && !run && !error && <p className="empty">Loading {view.runId}…</p>}
            {view.kind === 'case' && run && (
                <CaseDetail
                    // Remounted per case and not per reload: a new case starts
                    // with nothing open, a reload of the one on screen keeps
                    // every fold the reader opened.
                    key={`${view.runId}/${view.caseId}`}
                    summary={run}
                    runIds={[view.runId]}
                    caseId={view.caseId}
                    backLabel={run.label || view.runId}
                    generation={generation}
                    onBack={() => navigate(view.runId)}
                />
            )}
            {view.kind === 'case' && !run && !error && <p className="empty">Loading {view.runId}…</p>}
            {view.kind === 'suite' && suite && (
                <SuiteView
                    suite={suite}
                    digest={view.digest}
                    onSelect={navigate}
                    onSelectCase={(caseId) => navigateSuiteCase(view.digest, caseId)}
                />
            )}
            {view.kind === 'suite' && !suite && !error && <p className="empty">Merging {view.digest}…</p>}
            {view.kind === 'suiteCase' && suite && (
                <CaseDetail
                    key={`${view.digest}/${view.caseId}`}
                    summary={suite}
                    runIds={(suite.submissions ?? []).map((entry) => entry.run_id)}
                    caseId={view.caseId}
                    backLabel={suite.manifest.suite?.name ?? `suite ${view.digest}`}
                    generation={generation}
                    onBack={() => navigateSuite(view.digest)}
                />
            )}
            {view.kind === 'suiteCase' && !suite && !error && <p className="empty">Merging {view.digest}…</p>}
        </div>
    )
}

function Overview({
    index,
    onSelect,
    onSelectSuite,
}: {
    index: RunIndex
    onSelect: (runId: string) => void
    onSelectSuite: (digest: string) => void
}) {
    return (
        <main>
            <section>
                <h2>Suites</h2>
                <p className="section-lead">
                    Every run that measured the same cases against the same fixture and target, merged into one
                    table. This is the answer the suite gives; a single run is one contributor's share of it.
                </p>
                <SuiteList index={index} onSelect={onSelectSuite} />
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
 * A suite: several submissions, one answer.
 *
 * Deliberately the same components as a single run, because it is the same
 * question asked of more rows. What it adds is who the rows came from — an arm
 * here can rest on a single submission, and the table cannot say so on its own.
 *
 * There is no baseline delta. A pinned baseline is a run, and comparing a suite
 * against one of its own submissions would put the same rows on both sides.
 */
function SuiteView({
    suite,
    digest,
    onSelect,
    onSelectCase,
}: {
    suite: RunSummary
    digest: string
    onSelect: (runId: string) => void
    onSelectCase: (caseId: string) => void
}) {
    const arms = [...suite.arms].sort((a, b) => Number(b.is_control) - Number(a.is_control) || a.id.localeCompare(b.id))
    const contributors = suite.submissions ?? []

    return (
        <main>
            <section className="run-header">
                <h1>{suite.manifest.suite?.name ?? 'Suite'}</h1>
                <p className="muted">
                    {contributors.length} submission{contributors.length === 1 ? '' : 's'} · fingerprint{' '}
                    <span className="mono">{digest}</span>
                    {suite.manifest.suite?.description && (
                        <span className="block">{suite.manifest.suite.description.trim()}</span>
                    )}
                </p>
                <ul className="stats">
                    <li>
                        <span className="stat-value">{suite.totals.rows}</span>
                        <span className="stat-label">rows</span>
                    </li>
                    <li>
                        <span className="stat-value">{arms.length}</span>
                        <span className="stat-label">arms</span>
                    </li>
                    <li>
                        <span className="stat-value">{suite.totals.void}</span>
                        <span className="stat-label">void</span>
                    </li>
                    <li>
                        <span className="stat-value">{suite.totals.judge_pending}</span>
                        <span className="stat-label">awaiting judge</span>
                    </li>
                    <li>
                        <span className="stat-value">{usd(suite.totals.cost_usd)}</span>
                        <span className="stat-label">total cost</span>
                    </li>
                </ul>
            </section>

            <section>
                <h2>Claim table</h2>
                <Provisional run={suite} planned={null} />
                <ArmTable arms={arms} pooled />
            </section>

            <section>
                <h2>Submissions</h2>
                <Contributors contributors={contributors} onSelect={onSelect} />
            </section>

            <section>
                <h2>Per case</h2>
                <p className="section-lead">
                    Open a case to read every submission's attempt at it side by side.
                </p>
                <CaseMatrix cases={suite.cases} arms={arms} onSelect={onSelectCase} />
            </section>

            <section>
                <h2>Tool ledger</h2>
                <ToolLedger run={suite} />
            </section>

            <section>
                <h2>Provenance</h2>
                <p className="section-lead">
                    Every submission's tools, models and harnesses; everything else from the most recent.
                    Submissions that disagree about what a model, a subject or the judge names never merge
                    in the first place.
                </p>
                <Provenance manifest={suite.manifest} arms={arms} />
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
 *
 * Every reason the table is not final is said here, in one place. The rows carry
 * their own marks, but the reader deciding whether to believe the page needs the
 * whole caveat at once rather than a warning above the table and another below
 * it, saying the same thing twice.
 */
function Provisional({ run, planned }: { run: RunSummary; planned: number | null }) {
    const pending = run.totals.judge_pending
    // Two shortfalls, never reported as one: a pending row was answered and is
    // waiting on the judge, a missing one was never put to the agent. Rolled
    // together they tell an arm that answered every question that it did not.
    //
    // A submission knows how many rows it planned, which counts an arm that
    // produced nothing at all; a suite has no single plan, so there the count
    // comes from the arms, which can only see the arms that ran.
    const unrun =
        planned !== null ? planned - run.totals.rows : run.arms.reduce((sum, arm) => sum + arm.cases_missing, 0)
    const partial = run.arms.filter((arm) => !arm.complete).length
    if (unrun <= 0 && pending <= 0 && partial <= 0) {
        return null
    }

    const arms = partial === run.arms.length ? 'Every arm' : `${partial} of ${run.arms.length} arms`
    // "Every arm holds", "1 of 4 arms holds", "3 of 4 arms hold" — the subject
    // is the count, not the word "arms".
    const holds = partial === 1 || partial === run.arms.length ? 'holds' : 'hold'

    return (
        <p className="caveat">
            <strong>Provisional.</strong>{' '}
            {unrun > 0 && `${unrun} planned ${unrun === 1 ? 'row has' : 'rows have'} not run yet. `}
            {pending > 0 && (
                <>
                    {pending} recorded {pending === 1 ? 'row is' : 'rows are'} still awaiting the judge —{' '}
                    <code>bench judge</code> {pending === 1 ? 'grades it' : 'grades them'}.{' '}
                </>
            )}
            {partial > 0 && (
                <>
                    {arms} {holds} a verdict on less of the suite than was
                    asked, so {partial === 1 ? 'that rate is' : 'those rates are'} a progress report rather than a
                    result — and each Δ is taken only over the cases the arm and its control both have a verdict on.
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
