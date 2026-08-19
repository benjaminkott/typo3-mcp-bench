import { useEffect, useState, type ReactNode } from 'react'
import { getText, loadLedger } from '../api'
import type { LedgerRow, RunSummary } from '../types'
import { duration, plain, tokens, usd } from '../format'

/**
 * One case, as it actually went: what was asked, what was true, what came back.
 *
 * Reads across several submissions, because a suite is the unit a reader
 * compares in and a suite's row has no single run behind it. Getting from a
 * number to the answer that produced it should not require working out which
 * submission it came from first — that is the trip nobody makes, and not making
 * it is how a wrong check survives.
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
    summary,
    runIds,
    caseId,
    backLabel,
    generation,
    onBack,
}: {
    summary: RunSummary
    runIds: string[]
    caseId: string
    backLabel: string
    /**
     * Bumped when the page refreshes, so a case open while a sweep writes picks
     * up the rows it appended. Nothing here is cleared on a refresh: the caller
     * remounts on a change of case, and re-reading the same one has to leave
     * what the reader opened open.
     */
    generation: number
    onBack: () => void
}) {
    const [rows, setRows] = useState<LedgerRow[] | null>(null)
    const [oracle, setOracle] = useState<string | null>(null)
    const [error, setError] = useState<string | null>(null)
    const key = runIds.join(',')

    useEffect(() => {
        let cancelled = false
        setError(null)

        const ids = key.split(',')
        Promise.all(ids.map((id) => loadLedger(id))).then(
            (ledgers) =>
                !cancelled &&
                setRows(
                    ledgers
                        .flat()
                        .filter((row) => row.case === caseId)
                        .sort((a, b) => a.arm.localeCompare(b.arm) || a.rep - b.rep),
                ),
            (e: Error) => !cancelled && setError(e.message),
        )

        // Every submission asked the same case against the same fixture and
        // target, so their oracles agree; the first one that has it answers for
        // all. A missing oracle is normal — a case whose truth is a rubric
        // produces none — so it never becomes an error.
        void (async () => {
            for (const id of ids) {
                try {
                    const text = await getText(`${id}/oracles/${caseId}.txt`)
                    if (!cancelled) {
                        setOracle(text)
                    }
                    return
                } catch {
                    // try the next run
                }
            }
            if (!cancelled) {
                setOracle(null)
            }
        })()

        return () => {
            cancelled = true
        }
    }, [key, caseId, generation])

    const benchCase = summary.cases.find((entry) => entry.id === caseId)
    const manifestCase = (summary.manifest.cases ?? []).find((entry) => entry.id === caseId)

    return (
        <main>
            <section className="run-header">
                <p className="muted">
                    <button type="button" className="row-link" onClick={onBack}>
                        ← {backLabel}
                    </button>
                </p>
                <h1>{benchCase?.title ?? caseId}</h1>
                <p className="muted">
                    <span className="mono">{caseId}</span> · {benchCase?.family ?? 'case'}
                    {manifestCase?.has_trap ? ' · carries a trap' : ''}
                </p>
            </section>

            {/* Side by side, because they are two different things about the
                same case: the words that were sent, and the terms they are
                graded on. Stacked, the second read as a further paragraph of
                the first — and neither used the width the page has. */}
            <section className="ask">
                <div>
                    <h2>The question</h2>
                    {manifestCase?.prompt ? (
                        <blockquote className="question">{manifestCase.prompt.trim()}</blockquote>
                    ) : (
                        <p className="empty">
                            This run was recorded before prompts were written into the manifest. The wording is
                            in <code>cases/{benchCase?.family ?? '…'}/{caseId}.yaml</code> at the commit it ran
                            against.
                        </p>
                    )}
                </div>

                {(manifestCase?.notes || manifestCase?.judge_rubric) && (
                    <div>
                        <h2>How it is graded</h2>
                        {manifestCase.notes && <p className="aside">{manifestCase.notes.trim()}</p>}
                        {manifestCase.judge_rubric && (
                            <Fold label="Rubric the judge applied">
                                <p className="prose">{manifestCase.judge_rubric.trim()}</p>
                            </Fold>
                        )}
                    </div>
                )}
            </section>

            {oracle !== null && oracle.trim() !== '' && (
                <section>
                    <h2>Ground truth</h2>
                    <p className="section-lead">
                        Produced by the target itself before the agent ran, never by an assistant.
                    </p>
                    <Fold label="What was true" count={`${oracle.trim().split('\n').length} lines`}>
                        <pre className="transcript">{oracle.trim()}</pre>
                    </Fold>
                </section>
            )}

            <section>
                <h2>Answers</h2>
                {error && <p className="error">Could not read the ledger: {error}</p>}
                {rows === null && !error && <p className="empty">Reading the ledger…</p>}
                {rows?.length === 0 && <p className="empty">No arm ran this case here.</p>}
                {rows?.map((row) => (
                    <Attempt key={`${row.run_id}-${row.arm}-${row.rep}`} row={row} showRun={runIds.length > 1} />
                ))}
            </section>
        </main>
    )
}

function Attempt({ row, showRun }: { row: LedgerRow; showRun: boolean }) {
    const runId = row.run_id
    const [answer, setAnswer] = useState<string | null>(null)
    const [failed, setFailed] = useState(false)
    const [stepsOpen, setStepsOpen] = useState(false)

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
                        {/* In a suite one arm can hold rows from several submissions,
                            and which one an attempt came from is the difference
                            between "it reproduces" and "one person saw it". */}
                        {showRun ? ` · ${runId}` : ''}
                    </span>
                </div>
                <span className={`verdict verdict-${verdict(row)}`}>{verdict(row)}</span>
            </header>

            {/* Context is the token figure here, not billed input: it says what
                this attempt put into the conversation, where billed input mostly
                counts how many turns it took to do it. The billed pair is a
                hover away rather than gone. */}
            <p className="muted attempt-cost">
                {row.turns ?? 0} turns · {duration(row.duration_ms ?? 0)} · {usd(row.cost_usd ?? 0)} ·{' '}
                <span
                    title={`${tokens(row.total_input_tokens ?? row.input_tokens ?? 0)} billed in / ${tokens(row.output_tokens ?? 0)} out`}
                >
                    {tokens(row.context_tokens ?? 0)} context
                </span>{' '}
                · {row.mcp_calls ?? 0} MCP calls
                {/* Named, not counted, and only when one fired. A package ships
                    skills by the dozen and loads them almost never, so "0 skills"
                    on every attempt would say nothing on the line where the one
                    attempt that did load one has to stand out. */}
                {(row.skills_used ?? []).length > 0 && (
                    <> · skills: {(row.skills_used ?? []).join(', ')}</>
                )}
            </p>

            {row.void && <p className="note">Void: {row.void_reason ?? 'no reason recorded'}. Excluded from every rate.</p>}
            {row.error && <p className="note">Error: {row.error}</p>}

            {(row.checks ?? []).length > 0 && (
                <ul className="checks">
                    {(row.checks ?? []).map((check, i) => (
                        <li key={i} className={check.passed ? 'check-pass' : 'check-fail'}>
                            <span className="check-type">
                                {check.type}
                                {check.type === 'judge' && typeof row.judge_score === 'number'
                                    ? ` ${row.judge_score.toFixed(2)}`
                                    : ''}
                            </span>
                            {check.detail && <pre>{plain(check.detail).trim()}</pre>}
                        </li>
                    ))}
                </ul>
            )}

            {(row.workspace_changes ?? []).length > 0 && (
                <div className="block-open">
                    <h4>What it changed</h4>
                    <ul className="changed">
                        {(row.workspace_changes ?? []).map((path) => (
                            <li key={path} className="mono">
                                {path}
                            </li>
                        ))}
                    </ul>
                    {row.diff_file && <Diff runId={runId} file={row.diff_file} />}
                </div>
            )}

            {(row.tools ?? []).length > 0 && (
                <Fold
                    label="What it did"
                    count={`${(row.tools ?? []).length} calls · ${
                        // A skill the package ships is the tool under test just
                        // as much as its server is. Counting only the server
                        // would report a run that leaned entirely on a skill as
                        // never having touched the thing being measured.
                        (row.tools ?? []).filter((t) => t.server || t.skill).length
                    } to the tool under test`}
                    onToggle={setStepsOpen}
                >
                    {/* Older rows kept the call and not its arguments. Saying so
                        beats a column of empty space the reader has to interpret. */}
                    {(row.tools ?? []).every((tool) => !tool.input) && (
                        <p className="hint">
                            This run recorded which tools fired, not what they were called with.
                        </p>
                    )}
                    <Steps
                        runId={runId}
                        file={row.calls_file ?? null}
                        tools={row.tools ?? []}
                        open={stepsOpen}
                    />
                </Fold>
            )}

            {answer !== null && (
                <Fold label="The answer" count={`${answer.trim().split(/\s+/).length} words`}>
                    <p className="prose">{plain(answer).trim()}</p>
                </Fold>
            )}
            {failed && <p className="empty">The answer file for this attempt is not in the run directory.</p>}
        </article>
    )
}

/**
 * A section the reader opens when they want it.
 *
 * The page has to hold three attempts at one case, each with its checks, its
 * file list, twenty tool calls and a full answer. Open, that is a document
 * nobody scrolls to the end of. The verdict and the reason for it are what a
 * reader came for; everything explaining *how* is one click away, with a
 * summary saying how much is behind it so the click is an informed one.
 */
function Fold({
    label,
    count,
    children,
    onToggle,
}: {
    label: string
    count?: string
    children: ReactNode
    onToggle?: (open: boolean) => void
}) {
    return (
        <details className="fold" onToggle={(event) => onToggle?.(event.currentTarget.open)}>
            <summary>
                {label}
                {count !== undefined && <span className="fold-count">{count}</span>}
            </summary>
            <div className="fold-body">{children}</div>
        </details>
    )
}

/**
 * The sequence the agent actually ran, and what each call answered.
 *
 * The size of a call is given in tokens rather than bytes, because tokens are
 * what a call costs the run: bytes are what crossed the wire, and the two come
 * apart completely for anything that puts text into the context by another
 * route. Where one turn issued several calls they share the turn's growth, and
 * a tilde marks the figure as a share rather than a measurement of that call
 * alone. A dash is a step whose cost cannot be established — the last one, with
 * no turn after it to read the growth from.
 *
 * The answers are fetched on opening rather than with the page. A row says a
 * call returned four kilobytes; only the four kilobytes say whether the tool
 * answered the question or buried it, and that is a question a few readers ask
 * about a few runs.
 */
function Steps({
    runId,
    file,
    tools,
    open,
}: {
    runId: string
    file: string | null
    tools: NonNullable<LedgerRow['tools']>
    open: boolean
}) {
    const [outputs, setOutputs] = useState<Record<number, ToolAnswer> | null>(null)

    useEffect(() => {
        if (!open || file === null || outputs !== null) {
            return
        }
        let cancelled = false
        getText(`${runId}/calls/${file}`).then(
            (text) => !cancelled && setOutputs(parseAnswers(text)),
            () => !cancelled && setOutputs({}),
        )

        return () => {
            cancelled = true
        }
    }, [open, file, outputs, runId])

    // In order. A response says what an agent claims to have done; this is the
    // sequence it actually ran, and for a case that passed for the wrong reason
    // it is the only place that shows.
    return (
        <ol className="steps">
            {tools.map((tool, i) => {
                const answer = outputs?.[i + 1]

                return (
                    <li key={i} className={tool.failed ? 'step-failed' : undefined}>
                        <span className="step-n">{i + 1}</span>
                        <span className={tool.server || tool.skill ? 'step-name is-mcp' : 'step-name'}>
                            {tool.skill && <span className="step-kind">skill</span>}
                            {tool.short_name}
                        </span>
                        <span className="step-input">
                            <Arguments input={tool.input} />
                        </span>
                        <span className="step-size" title="Tokens this step added to the context">
                            {stepSize(tool)}
                        </span>
                        {answer !== undefined && (
                            <details className="step-out">
                                <summary>What it answered</summary>
                                <pre>
                                    {answer.output}
                                    {answer.truncated && (
                                        <span className="muted">{'\n… cut after 16 kB'}</span>
                                    )}
                                </pre>
                            </details>
                        )}
                    </li>
                )
            })}
        </ol>
    )
}

interface ToolAnswer {
    output: string
    truncated: boolean
}

/** One JSON object per line; a half-written last line loses that answer, not the list. */
function parseAnswers(text: string): Record<number, ToolAnswer> {
    const answers: Record<number, ToolAnswer> = {}
    for (const line of text.split('\n')) {
        if (line.trim() === '') {
            continue
        }
        try {
            const record = JSON.parse(line) as { n?: number; output?: string; truncated?: boolean }
            if (typeof record.n === 'number') {
                answers[record.n] = { output: record.output ?? '', truncated: record.truncated === true }
            }
        } catch {
            continue
        }
    }

    return answers
}

function stepSize(tool: NonNullable<LedgerRow['tools']>[number]): string {
    if (typeof tool.context_tokens !== 'number') {
        return '—'
    }
    const shared = (tool.step_calls ?? 1) > 1

    return `${shared ? '~' : ''}${tokens(tool.context_tokens)}`
}

/**
 * The patch itself, folded away.
 *
 * The list of paths answers "did it touch the right files"; only the patch
 * answers "was the change right", and that is the question a code-change case
 * exists to ask. Fetched on opening rather than with the page, because most
 * readers want the verdict and a few want the diff.
 */
function Diff({ runId, file }: { runId: string; file: string }) {
    const [patch, setPatch] = useState<string | null>(null)
    const [open, setOpen] = useState(false)

    useEffect(() => {
        if (!open || patch !== null) {
            return
        }
        let cancelled = false
        getText(`${runId}/diffs/${file}`).then(
            (text) => !cancelled && setPatch(text),
            () => !cancelled && setPatch('The patch is not in this run directory.'),
        )

        return () => {
            cancelled = true
        }
    }, [open, patch, runId, file])

    return (
        <details className="fold diff" onToggle={(event) => setOpen(event.currentTarget.open)}>
            {/* No count: the list above includes files outside the repository's
                tracking — a database, a cache — and a number that disagrees with
                what opens is worse than no number. */}
            <summary>The patch</summary>
            <div className="fold-body">
                <pre>
                    {patch === null
                        ? 'Reading…'
                        : patch.split('\n').map((line, i) => (
                              <span key={i} className={lineClass(line)}>
                                  {line}
                                  {'\n'}
                              </span>
                          ))}
                </pre>
            </div>
        </details>
    )
}

/**
 * Which kind of line this is, from its first character.
 *
 * A patch already states that; re-deriving it by parsing hunks would be one
 * more thing to get wrong. `+++`/`---` are file headers rather than content,
 * so they are checked first.
 */
function lineClass(line: string): string | undefined {
    if (line.startsWith('+++') || line.startsWith('---') || line.startsWith('diff ') || line.startsWith('index ')) {
        return 'diff-head'
    }
    if (line.startsWith('@@')) {
        return 'diff-hunk'
    }
    if (line.startsWith('+')) {
        return 'diff-add'
    }
    if (line.startsWith('-')) {
        return 'diff-del'
    }

    return undefined
}

/**
 * A call's arguments, as fields rather than a JSON blob.
 *
 * The record keeps the encoded form because it is faithful to what the harness
 * reported; what a reader wants is the command, not the envelope around it.
 * Which key holds the interesting value is not knowable without knowing the
 * tool, so every field is shown and the keys are made quiet instead.
 */
function Arguments({ input }: { input?: string }) {
    if (!input) {
        return null
    }

    let parsed: unknown
    try {
        parsed = JSON.parse(input)
    } catch {
        return <code>{input}</code>
    }

    if (typeof parsed !== 'object' || parsed === null || Array.isArray(parsed)) {
        return <code>{String(parsed)}</code>
    }

    return (
        <>
            {Object.entries(parsed as Record<string, unknown>).map(([key, value]) => (
                <span key={key} className="arg">
                    <span className="arg-key">{key}</span>
                    <code>{typeof value === 'string' ? value : JSON.stringify(value)}</code>
                </span>
            ))}
        </>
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
