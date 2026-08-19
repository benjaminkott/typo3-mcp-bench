import type { ArmSummary, CaseSummary } from '../types'
import { duration, percent, tokens, usd } from '../format'

/**
 * Where a provision helps, case by case.
 *
 * The aggregate can only say "better on average"; this is what tells a
 * maintainer which part of the surface to work on next. Cells are shaded by
 * success rate rather than reduced to pass/fail, because five repetitions that
 * split three-two is a different fact than five that all pass.
 *
 * An empty cell means the arm never ran that case. A cell awaiting the judge
 * says so — it is a verdict that has not arrived, not a hole in the matrix.
 *
 * A cell carries the verdict and what it took together, on two lines. "Does it
 * help" and "what did it cost here" are the same question asked of one case: a
 * tool that lifts one case from failing to passing while tripling the turns on
 * five others is a win in the first half and a loss in the second, and putting
 * them behind a switch means nobody sees both.
 */
export function CaseMatrix({
    cases,
    arms,
    onSelect,
}: {
    cases: CaseSummary[]
    arms: ArmSummary[]
    onSelect?: (caseId: string) => void
}) {
    if (cases.length === 0) {
        return <p className="empty">No cases recorded.</p>
    }

    const families = [...new Set(cases.map((c) => c.family))].sort()

    return (
        <div className="scroll">
            <table className="matrix">
                <thead>
                    <tr>
                        <th>Case</th>
                        {arms.map((arm) => (
                            <th key={arm.id} className="num" title={arm.id}>
                                {arm.provision}
                                <span className="th-sub">{arm.model}</span>
                            </th>
                        ))}
                    </tr>
                </thead>
                {families.map((family) => (
                    <tbody key={family}>
                        <tr className="family-row">
                            <th colSpan={arms.length + 1}>{family}</th>
                        </tr>
                        {cases
                            .filter((c) => c.family === family)
                            .map((benchCase) => (
                                <tr key={benchCase.id}>
                                    <td>
                                        <div className="case-id">
                                            {onSelect ? (
                                                <button
                                                    type="button"
                                                    className="row-link"
                                                    onClick={() => onSelect(benchCase.id)}
                                                >
                                                    {benchCase.id}
                                                </button>
                                            ) : (
                                                benchCase.id
                                            )}
                                        </div>
                                        <div className="case-title">{benchCase.title}</div>
                                    </td>
                                    {arms.map((arm) => {
                                        const metrics = benchCase.arms[arm.id]
                                        if (!metrics || metrics.runs === 0) {
                                            return (
                                                <td key={arm.id} className="num muted">
                                                    —
                                                </td>
                                            )
                                        }
                                        // Ran but ungraded is not the same fact as never
                                        // ran, and a dash for both reads as a gap in
                                        // coverage rather than a pending verdict.
                                        if (metrics.graded === 0) {
                                            return (
                                                <td
                                                    key={arm.id}
                                                    className="num muted pending"
                                                    title={`${metrics.runs} run(s), none graded yet`}
                                                >
                                                    judge?
                                                </td>
                                            )
                                        }
                                        const rate = metrics.success_rate ?? 0
                                        return (
                                            <td
                                                key={arm.id}
                                                className="num cell"
                                                style={{ '--rate': rate } as React.CSSProperties}
                                                title={`${percent(rate)} · median ${usd(metrics.median_cost_usd)}`}
                                            >
                                                <span className="cell-verdict">
                                                    {metrics.passed}/{metrics.graded}
                                                </span>
                                                {/* What the work cost, in the two
                                                    currencies a reader is deciding
                                                    between: the context it consumed
                                                    and the time it took. Turns says
                                                    how much of both to expect. */}
                                                <span className="cell-cost">
                                                    {metrics.median_turns} turns ·{' '}
                                                    {tokens(metrics.median_context_tokens)} ctx ·{' '}
                                                    {duration(metrics.median_duration_ms)}
                                                </span>
                                            </td>
                                        )
                                    })}
                                </tr>
                            ))}
                    </tbody>
                ))}
            </table>
        </div>
    )
}
