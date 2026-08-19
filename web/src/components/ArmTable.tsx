import type { ArmSummary } from '../types'
import { deltaPercent, duration, money, percent, tokens, tone, usd } from '../format'

/**
 * The claim table: is this provision worth installing?
 *
 * Success is shown next to what it cost, and the delta column is against the
 * control arm on the same harness, model and target — so the comparison
 * isolates the provision rather than mixing in a model change. Cheap and wrong
 * is not a win, which is why cost-per-success sits in the same row.
 *
 * Every column says its own unit under its name. "Cost" alone is three
 * different numbers — what the arm spent in total, what one case cost, what one
 * passing case cost — and a reader who has to guess which one they are looking
 * at is looking at a number they cannot use.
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
                        <th className="num">
                            Passed<span className="th-sub">of graded</span>
                        </th>
                        <th className="num">
                            Success<span className="th-sub">rate</span>
                        </th>
                        <th className="num">
                            Δ control<span className="th-sub">points</span>
                        </th>
                        <th className="num">
                            Halluc.<span className="th-sub">trap taken</span>
                        </th>
                        <th className="num">
                            Cost<span className="th-sub">total</span>
                        </th>
                        <th className="num">
                            Cost<span className="th-sub">per case</span>
                        </th>
                        <th className="num">
                            Cost<span className="th-sub">per pass</span>
                        </th>
                        <th className="num">
                            Turns<span className="th-sub">median</span>
                        </th>
                        <th className="num">
                            Time<span className="th-sub">median</span>
                        </th>
                        <th className="num">
                            Tokens<span className="th-sub">in / out</span>
                        </th>
                        <th className="num">
                            MCP<span className="th-sub">calls</span>
                        </th>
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
                                    {/* Whose baseline this row is compared against. Same
                                        fingerprint, so the comparison holds — but a different
                                        machine on a different day, which is worth knowing
                                        before reading six points as a finding. */}
                                    {arm.delta_vs_control?.across_runs && (
                                        <span
                                            title={`Δ measured against the control in ${arm.delta_vs_control.control_from ?? 'another submission'} — same fingerprint, different machine and day`}
                                        >
                                            {' · '}Δ borrowed
                                        </span>
                                    )}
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
                            <td className="num">{money(arm.total_cost_usd)}</td>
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
