import type { ArmSummary } from '../types'
import { deltaPercent, duration, percent, tokens, tone, usd } from '../format'

/**
 * The claim table: is this provision worth installing?
 *
 * Success is shown next to what it cost, and the delta column is against the
 * control arm on the same harness, model and target — so the comparison
 * isolates the provision rather than mixing in a model change. Cheap and wrong
 * is not a win, which is why cost-per-success sits in the same row.
 *
 * Every number after "success" is a median over the arm's rows. The headers are
 * clipped to keep the headline table inside the page: a claim table whose last
 * column is off the edge is one nobody reads to the end.
 *
 * Money is not the only price. Median time sits beside it because a tool that
 * leaves success unchanged and doubles how long an answer takes has not broken
 * even, and nothing else on the page would say so. Tokens are shown as both
 * halves for the same reason: a package that adds fifty thousand tokens of
 * schema and one that makes the model answer at three times the length are
 * different problems arriving on the same bill.
 */
export function ArmTable({ arms }: { arms: ArmSummary[] }) {
    if (arms.length === 0) {
        return <p className="empty">No arms recorded.</p>
    }

    return (
        <div className="scroll">
            <table>
                <thead>
                    <tr>
                        <th>Arm</th>
                        <th className="num">Passed</th>
                        <th className="num">Success</th>
                        <th className="num">Δ ctrl</th>
                        <th className="num">Halluc.</th>
                        <th className="num">Cost</th>
                        <th className="num">Cost/win</th>
                        <th className="num">Turns</th>
                        <th className="num">Time</th>
                        <th className="num">Tok in/out</th>
                        <th className="num">MCP</th>
                    </tr>
                </thead>
                <tbody>
                    {arms.map((arm) => (
                        <tr key={arm.id} className={arm.is_control ? 'is-control' : undefined}>
                            <td>
                                <div className="arm-name">{arm.provision}</div>
                                <div className="arm-meta">
                                    {arm.harness} · {arm.model} · {arm.target}
                                    {arm.is_control ? ' · control' : ''}
                                </div>
                            </td>
                            <td className="num">
                                {arm.passed}/{arm.graded}
                            </td>
                            <td className="num strong">{percent(arm.success_rate)}</td>
                            <td className={`num tone-${tone(arm.delta_vs_control?.success_rate, true)}`}>
                                {arm.delta_vs_control ? deltaPercent(arm.delta_vs_control.success_rate) : '—'}
                            </td>
                            <td className="num">{percent(arm.hallucination_rate)}</td>
                            <td className="num">{usd(arm.median_cost_usd)}</td>
                            <td className="num">{usd(arm.cost_per_success)}</td>
                            <td className="num">{arm.median_turns}</td>
                            <td className="num">{duration(arm.median_duration_ms)}</td>
                            <td className="num">
                                {tokens(arm.median_input_tokens)}<span className="muted">/{tokens(arm.median_output_tokens)}</span>
                            </td>
                            <td className="num">{arm.mcp_calls}</td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    )
}
