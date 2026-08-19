import type { IndexEntry, RunIndex } from '../types'
import { percent, timestamp, usd } from '../format'

/** Every recorded run, newest first, with the pinned baseline marked. */
export function RunList({ index, onSelect }: { index: RunIndex; onSelect: (runId: string) => void }) {
    if (index.runs.length === 0) {
        return (
            <p className="empty">
                No runs recorded yet. Start one with <code>bench run</code>.
            </p>
        )
    }

    return (
        <div className="scroll">
            <table>
                <thead>
                    <tr>
                        <th>Run</th>
                        <th>Models</th>
                        <th>Provisions</th>
                        <th className="num">Rows</th>
                        <th className="num">Best success</th>
                        <th className="num">Cost</th>
                    </tr>
                </thead>
                <tbody>
                    {index.runs.map((run) => (
                        <tr key={run.run_id} onClick={() => onSelect(run.run_id)} className="clickable">
                            <td>
                                <div className="arm-name">
                                    {/* The whole row stays clickable for the mouse, but the
                                        name is a real control so the table can be reached by
                                        keyboard and announced as a list of links. */}
                                    <button
                                        type="button"
                                        className="row-link"
                                        onClick={(event) => {
                                            event.stopPropagation()
                                            onSelect(run.run_id)
                                        }}
                                    >
                                        {run.label || run.run_id}
                                    </button>
                                    {index.baseline?.run_id === run.run_id && <span className="pill">baseline</span>}
                                </div>
                                <div className="arm-meta">{timestamp(run.started_at)}</div>
                            </td>
                            <td className="muted">{run.models.join(', ')}</td>
                            <td className="muted">{run.provisions.join(', ')}</td>
                            <td className="num">{run.totals.rows}</td>
                            <td className="num strong">{percent(bestSuccess(run))}</td>
                            <td className="num">{usd(run.totals.cost_usd)}</td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    )
}

function bestSuccess(run: IndexEntry): number | null {
    const rates = run.arms.map((arm) => arm.success_rate).filter((rate): rate is number => rate !== null)
    return rates.length > 0 ? Math.max(...rates) : null
}
