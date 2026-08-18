import type { RunSummary } from '../types'
import { tokens } from '../format'

/**
 * The other half of the claim.
 *
 * A provision that raises success by ten points while adding twelve thousand
 * tokens to every request has not obviously won, and this is the only view that
 * puts both numbers in front of the same reader.
 */
export function TaxPanel({ run }: { run: RunSummary }) {
    const tax = run.context_tax
    if (!tax || tax.measurements.length === 0) {
        return (
            <p className="empty">
                No context tax measured for this run. Run <code>bench tax</code> to add it.
            </p>
        )
    }

    const armById = new Map(run.arms.map((arm) => [arm.id, arm]))

    return (
        <div className="scroll">
            <table>
                <thead>
                    <tr>
                        <th>Arm</th>
                        <th className="num">Without</th>
                        <th className="num">With</th>
                        <th className="num">Tax per request</th>
                        <th className="num">Success gained</th>
                    </tr>
                </thead>
                <tbody>
                    {tax.measurements.map((measurement) => {
                        const arm = armById.get(measurement.arm)
                        const gain = arm?.delta_vs_control?.success_rate ?? null
                        return (
                            <tr key={measurement.arm}>
                                <td>
                                    <div className="arm-name">{measurement.provision}</div>
                                    <div className="arm-meta">{measurement.arm}</div>
                                </td>
                                <td className="num muted">{tokens(measurement.baseline_tokens)}</td>
                                <td className="num">{tokens(measurement.provisioned_tokens)}</td>
                                <td className="num strong">+{tokens(measurement.tax_tokens)}</td>
                                <td className="num">{gain === null ? '—' : `${(gain * 100).toFixed(0)} pp`}</td>
                            </tr>
                        )
                    })}
                </tbody>
            </table>
        </div>
    )
}
