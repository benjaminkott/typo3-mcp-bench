import { useState } from 'react'
import type { ArmSummary, CaseSummary, FamilyMetrics } from '../types'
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
 * What a cell *says* is switchable, because "does it help" and "what does it
 * cost here" are different questions about the same grid: a tool can lift one
 * case from failing to passing and triple the time on five others, and only the
 * second view shows that. The shading stays tied to success throughout, so
 * changing the number never changes what the colour means.
 */

type Metric = 'success' | 'time' | 'cost' | 'turns'

const METRICS: { key: Metric; label: string; of: (m: FamilyMetrics) => string }[] = [
    { key: 'success', label: 'Passed', of: (m) => `${m.passed}/${m.graded}` },
    { key: 'time', label: 'Median time', of: (m) => duration(m.median_duration_ms) },
    { key: 'cost', label: 'Median cost', of: (m) => usd(m.median_cost_usd) },
    { key: 'turns', label: 'Median turns', of: (m) => tokens(m.median_turns) },
]
export function CaseMatrix({
    cases,
    arms,
    onSelect,
}: {
    cases: CaseSummary[]
    arms: ArmSummary[]
    onSelect?: (caseId: string) => void
}) {
    const [shown, setShown] = useState<Metric>('success')
    const metric = METRICS.find((entry) => entry.key === shown) ?? METRICS[0]

    if (cases.length === 0) {
        return <p className="empty">No cases recorded.</p>
    }

    const families = [...new Set(cases.map((c) => c.family))].sort()

    return (
        <>
        <div className="metric-switch" role="group" aria-label="What each cell shows">
            {METRICS.map((metric) => (
                <button
                    key={metric.key}
                    type="button"
                    className={metric.key === shown ? 'is-selected' : undefined}
                    onClick={() => setShown(metric.key)}
                >
                    {metric.label}
                </button>
            ))}
        </div>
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
                                                title={`${metrics.passed}/${metrics.graded} passed · ${percent(rate)} · ${duration(metrics.median_duration_ms)} · ${usd(metrics.median_cost_usd)}`}
                                            >
                                                {metric.of(metrics)}
                                            </td>
                                        )
                                    })}
                                </tr>
                            ))}
                    </tbody>
                ))}
            </table>
        </div>
        </>
    )
}
