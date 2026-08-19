import type { PoolEntry, RunIndex } from '../types'

/**
 * The pooled tables, which are what the benchmark is actually for.
 *
 * A run is one person's matrix on one afternoon. The question is what the suite
 * says once everyone's rows are in — and nobody can produce that alone, because
 * one contributor has a frontier model, another measures a different tool, and
 * a third submits only a baseline. A pool is every run that measured the same
 * cases against the same fixture and target, merged.
 *
 * A pool that shares a fingerprint and still cannot be merged is listed with
 * the reason rather than hidden. It is the one that needs someone to act.
 */
export function PoolList({ index, onSelect }: { index: RunIndex; onSelect: (digest: string) => void }) {
    const pools = index.pools ?? []
    const unpooled = index.runs.filter((run) => !run.fingerprint).length

    if (pools.length === 0) {
        return (
            <p className="empty">
                Nothing pooled yet. A pool appears once a run carries a fingerprint — every run recorded by
                the current version does.
            </p>
        )
    }

    return (
        <>
            <div className="scroll">
                <table>
                    <thead>
                        <tr>
                            <th>Pool</th>
                            <th className="num">Runs</th>
                            <th>Contributed</th>
                            <th className="num">Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        {pools.map((pool) => (
                            <tr
                                key={pool.digest}
                                className={pool.summary_url ? 'clickable' : undefined}
                                onClick={pool.summary_url ? () => onSelect(pool.digest) : undefined}
                            >
                                <td>
                                    <div className="arm-name">
                                        {pool.summary_url ? (
                                            <button
                                                type="button"
                                                className="row-link"
                                                onClick={(event) => {
                                                    event.stopPropagation()
                                                    onSelect(pool.digest)
                                                }}
                                            >
                                                {describe(pool)}
                                            </button>
                                        ) : (
                                            describe(pool)
                                        )}
                                    </div>
                                    <div className="arm-meta mono">
                                        {pool.digest} · {parts(pool)}
                                    </div>
                                </td>
                                <td className="num">{(pool.run_ids ?? []).length}</td>
                                <td className="muted wrap">{(pool.run_ids ?? []).join(', ')}</td>
                                <td className="num">
                                    {(pool.problems ?? []).length === 0 ? (
                                        <span className="muted">poolable</span>
                                    ) : (
                                        <span className="pill pill-warn">cannot merge</span>
                                    )}
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>

            {pools
                .filter((pool) => (pool.problems ?? []).length > 0)
                .map((pool) => (
                    <div key={pool.digest} className="error pool-problem">
                        <strong className="mono">{pool.digest}</strong>
                        {pool.problems.map((problem, i) => (
                            <pre key={i}>{problem}</pre>
                        ))}
                    </div>
                ))}

            {unpooled > 0 && (
                <p className="note">
                    {unpooled} run{unpooled === 1 ? '' : 's'} recorded before fingerprinting {unpooled === 1 ? 'is' : 'are'}{' '}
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
function describe(pool: PoolEntry): string {
    const count = pool.case_count ?? 0
    const targets = pool.targets ?? []
    const cases = count > 0 ? `${count} case${count === 1 ? '' : 's'}` : 'pool'

    return targets.length > 0 ? `${cases} on ${targets.join(', ')}` : cases
}

function parts(pool: PoolEntry): string {
    return Object.entries(pool.parts ?? {})
        .map(([name, digest]) => `${name} ${digest.slice(0, 8)}`)
        .join(' · ')
}
