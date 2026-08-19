import type { RunIndex, SuiteEntry } from '../types'

/**
 * The suites, which are what the benchmark is actually for.
 *
 * A run is one person's matrix on one afternoon; a suite is the set of
 * questions, and its answer is what every submission says together. Nobody can
 * produce that alone — one contributor has a frontier model, another measures a
 * different tool, a third submits only a baseline.
 *
 * A suite whose submissions cannot be merged is listed with the reason rather
 * than hidden. It is the one that needs someone to act.
 */
export function SuiteList({ index, onSelect }: { index: RunIndex; onSelect: (digest: string) => void }) {
    const suites = index.suites ?? []
    const unfingerprinted = index.runs.filter((run) => !run.fingerprint).length

    if (suites.length === 0) {
        return (
            <p className="empty">
                No suite yet. One appears as soon as a run carries a fingerprint — every run recorded by the
                current version does.
            </p>
        )
    }

    return (
        <>
            <div className="scroll">
                <table>
                    <thead>
                        <tr>
                            <th>Suite</th>
                            <th className="num">Runs</th>
                            <th>Submissions</th>
                            <th className="num">Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        {suites.map((suite) => (
                            <tr
                                key={suite.digest}
                                className={suite.summary_url ? 'clickable' : undefined}
                                onClick={suite.summary_url ? () => onSelect(suite.digest) : undefined}
                            >
                                <td>
                                    <div className="arm-name">
                                        {suite.summary_url ? (
                                            <button
                                                type="button"
                                                className="row-link"
                                                onClick={(event) => {
                                                    event.stopPropagation()
                                                    onSelect(suite.digest)
                                                }}
                                            >
                                                {describe(suite)}
                                            </button>
                                        ) : (
                                            describe(suite)
                                        )}
                                    </div>
                                    <div className="arm-meta mono">
                                        {suite.digest} · {parts(suite)}
                                    </div>
                                </td>
                                <td className="num">{(suite.run_ids ?? []).length}</td>
                                <td className="muted wrap">{(suite.run_ids ?? []).join(', ')}</td>
                                <td className="num">
                                    {(suite.problems ?? []).length === 0 ? (
                                        <span className="muted">mergeable</span>
                                    ) : (
                                        <span className="pill pill-warn">cannot merge</span>
                                    )}
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>

            {suites
                .filter((suite) => (suite.problems ?? []).length > 0)
                .map((suite) => (
                    <div key={suite.digest} className="error suite-problem">
                        <strong className="mono">{suite.digest}</strong>
                        {suite.problems.map((problem, i) => (
                            <pre key={i}>{problem}</pre>
                        ))}
                    </div>
                ))}

            {unfingerprinted > 0 && (
                <p className="note">
                    {unfingerprinted} run{unfingerprinted === 1 ? '' : 's'} recorded before fingerprinting {unfingerprinted === 1 ? 'is' : 'are'}{' '}
                    left out. They carry no record of what they measured against, which is not something they
                    have in common.
                </p>
            )}
        </>
    )
}

/**
 * What a reader is choosing between: which suite, against which target.
 *
 * Written defensively because an index on disk can predate the fields it reads.
 * A results explorer that renders nothing at all is worse than one missing a
 * label, and `runs/` is meant to be openable years later.
 */
function describe(suite: SuiteEntry): string {
    const count = suite.case_count ?? 0
    const targets = suite.targets ?? []
    const cases = count > 0 ? `${count} case${count === 1 ? '' : 's'}` : 'no cases'
    const what = suite.name ? `${suite.name} · ${cases}` : cases

    return targets.length > 0 ? `${what} on ${targets.join(', ')}` : what
}

function parts(suite: SuiteEntry): string {
    return Object.entries(suite.parts ?? {})
        .map(([name, digest]) => `${name} ${digest.slice(0, 8)}`)
        .join(' · ')
}
