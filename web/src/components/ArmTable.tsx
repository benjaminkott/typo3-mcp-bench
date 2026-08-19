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
 * Related figures share a column and stack, because a table with one number per
 * column does not fit a screen and one that scrolls sideways is one nobody
 * compares rows in. What they must not lose by sharing is which number they
 * are: "cost" alone is three — what the suite cost, what one case costs, what
 * one *passing* case costs — so each carries its own unit where it stands,
 * rather than in a header the eye has left behind.
 *
 * Money is not the only price. Time sits with the turns it took because a tool
 * that leaves success unchanged and doubles how long an answer takes has not
 * broken even, and nothing else on the page would say so. Tokens are shown as
 * both halves for the same reason: a package that adds fifty thousand tokens of
 * schema and one that makes the model answer at three times the length are
 * different problems arriving on the same bill.
 *
 * Totals, not medians, for everything a run spends. The question this table
 * answers is what asking one arm the whole suite cost, and a median describes
 * one typical case while hiding the arm that is ordinary sixteen times and
 * catastrophic once. They are comparable only across arms that answered the
 * same questions, and the verdicts column is what says whether they did.
 *
 * Context is the token column that means something. Input counts what was
 * billed, which re-reads the whole prefix once per turn and therefore tracks
 * how many turns an arm took more than what it actually read; context counts
 * what entered the conversation, once each.
 *
 * Coverage comes before any of it. A success rate divides by the verdicts that
 * came back, so an arm holding one verdict of seventeen questions reads as a
 * perfect score — the most flattering number on the page produced by the least
 * evidence. The verdicts column and the partial marker are what stop that being
 * read as a result, row by row; what it means for the table as a whole is said
 * once above it, in the provisional caveat, rather than a second time here.
 *
 * Verdicts rather than answers, because the two shortfalls behind a partial row
 * are different: a question can be answered and still ungraded, and telling an
 * arm that answered everything that it answered less than it was asked is the
 * kind of wrong that costs the rest of the page its credibility.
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
                            Verdicts<span className="th-sub">of asked</span>
                        </th>
                        <th className="num">
                            Passed<span className="th-sub">of graded</span>
                        </th>
                        <th className="num">
                            Success<span className="th-sub">rate</span>
                        </th>
                        <th className="num">
                            Δ control<span className="th-sub">shared cases</span>
                        </th>
                        <th className="num">
                            Halluc.<span className="th-sub">trap taken</span>
                        </th>
                        <th className="num">
                            Cost<span className="th-sub">total · per case · per pass</span>
                        </th>
                        <th className="num">
                            Work<span className="th-sub">turns · time</span>
                        </th>
                        <th className="num">
                            Context<span className="th-sub">total · billed in / out</span>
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
                            <td className={`num${arm.complete ? '' : ' incomplete'}`}>
                                {arm.cases_graded}/{arm.cases_expected}
                                {!arm.complete && (
                                    <span
                                        className="pill pill-warn"
                                        title={outstanding(arm)}
                                    >
                                        partial
                                    </span>
                                )}
                            </td>
                            <td className="num">
                                {arm.passed}/{arm.graded}
                            </td>
                            <td className="num strong">{percent(arm.success_rate)}</td>
                            {/* Taken over the cases both arms answered, so on a
                                partial table it is deliberately not the difference
                                between the two success rates in the row above. The
                                count says what it rests on. */}
                            <td className={`num tone-${tone(arm.delta_vs_control?.success_rate, true)}`}>
                                {arm.delta_vs_control === null || arm.delta_vs_control.shared_cases === 0 ? (
                                    <span title={arm.is_control ? undefined : 'no case was answered by both this arm and its control'}>
                                        —
                                    </span>
                                ) : (
                                    <>
                                        {deltaPercent(arm.delta_vs_control.success_rate)}
                                        {arm.delta_vs_control.shared_cases < arm.cases_expected && (
                                            <span
                                                className="muted"
                                                title={`compared on the ${arm.delta_vs_control.shared_cases} case(s) both arms answered, of ${arm.cases_expected} asked`}
                                            >
                                                {' '}of {arm.delta_vs_control.shared_cases}
                                            </span>
                                        )}
                                    </>
                                )}
                            </td>
                            <td className="num">{percent(arm.hallucination_rate)}</td>
                            {/* Three prices in one column, and each says which it
                                is: the total is what the suite cost, per case is
                                what one question costs, per pass is what a right
                                answer costs — and only the last of the three
                                notices that cheap and wrong is not a win. */}
                            <td className="num">
                                {money(arm.total_cost_usd)}
                                <span className="num-sub">
                                    {usd(arm.median_cost_usd)}/case · {usd(arm.cost_per_success)}/pass
                                </span>
                            </td>
                            <td className="num">
                                {arm.total_turns}
                                <span className="num-sub">{duration(arm.total_duration_ms)}</span>
                            </td>
                            {/* Context above, billed below, because the two are read
                                in that order: what the work put into the conversation
                                is the number, and what the provider charged for
                                re-reading it every turn is the footnote. */}
                            <td className="num">
                                {tokens(arm.total_context_tokens)}
                                <span className="num-sub">
                                    {tokens(arm.total_input_tokens)} in · {tokens(arm.total_output_tokens)} out
                                </span>
                            </td>
                            <td className="num">{arm.mcp_calls}</td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    )
}

/** What is still owed on an arm, said in the two ways it gets fixed. */
function outstanding(arm: ArmSummary): string {
    const parts = []
    if (arm.cases_pending > 0) {
        parts.push(`${arm.cases_pending} answered, awaiting a verdict: ${arm.pending_cases.join(', ')}`)
    }
    if (arm.cases_missing > 0) {
        parts.push(`${arm.cases_missing} not run: ${arm.missing_cases.join(', ')}`)
    }

    return parts.join('\n')
}
