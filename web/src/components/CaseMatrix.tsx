import type { ArmSummary, CaseSummary } from '../types'
import { percent } from '../format'

/**
 * Where a provision helps, case by case.
 *
 * The aggregate can only say "better on average"; this is what tells a
 * maintainer which part of the surface to work on next. Cells are shaded by
 * success rate rather than reduced to pass/fail, because five repetitions that
 * split three-two is a different fact than five that all pass.
 */
export function CaseMatrix({ cases, arms }: { cases: CaseSummary[]; arms: ArmSummary[] }) {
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
                                        <div className="case-id">{benchCase.id}</div>
                                        <div className="case-title">{benchCase.title}</div>
                                    </td>
                                    {arms.map((arm) => {
                                        const metrics = benchCase.arms[arm.id]
                                        if (!metrics || metrics.graded === 0) {
                                            return (
                                                <td key={arm.id} className="num muted">
                                                    —
                                                </td>
                                            )
                                        }
                                        const rate = metrics.success_rate ?? 0
                                        return (
                                            <td
                                                key={arm.id}
                                                className="num cell"
                                                style={{ '--rate': rate } as React.CSSProperties}
                                                title={`${metrics.passed}/${metrics.graded} passed · ${percent(rate)}`}
                                            >
                                                {metrics.passed}/{metrics.graded}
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
