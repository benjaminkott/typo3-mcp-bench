import type { IndexEntry } from '../types'
import { percent, timestamp, usd } from '../format'

/**
 * Success over time, per provision.
 *
 * This is the view the within-run control arm cannot give: a control arm says
 * whether a provision helps today, a time series says whether the project is
 * getting better. Drawn as inline SVG rather than a chart library, because the
 * page has to work from a file:// copy of a run directory with nothing
 * installed.
 */
export function Timeline({ runs, onSelect }: { runs: IndexEntry[]; onSelect: (runId: string) => void }) {
    const ordered = [...runs].reverse()
    const series = new Map<string, { x: number; y: number | null; runId: string }[]>()

    ordered.forEach((run, index) => {
        run.arms.forEach((arm) => {
            const key = arm.provision
            const points = series.get(key) ?? []
            points.push({ x: index, y: arm.success_rate, runId: run.run_id })
            series.set(key, points)
        })
    })

    const withData = [...series.entries()].filter(([, points]) => points.some((p) => p.y !== null))
    if (ordered.length < 2 || withData.length === 0) {
        return (
            <p className="empty">
                A time series needs at least two runs with graded results. {ordered.length} recorded so far.
            </p>
        )
    }

    const width = 720
    const height = 240
    const pad = { top: 16, right: 16, bottom: 32, left: 40 }
    const plotWidth = width - pad.left - pad.right
    const plotHeight = height - pad.top - pad.bottom
    const stepX = ordered.length > 1 ? plotWidth / (ordered.length - 1) : 0

    const px = (x: number) => pad.left + x * stepX
    const py = (y: number) => pad.top + (1 - y) * plotHeight

    return (
        <div className="timeline">
            <svg viewBox={`0 0 ${width} ${height}`} role="img" aria-label="Success rate over time">
                {[0, 0.25, 0.5, 0.75, 1].map((tick) => (
                    <g key={tick}>
                        <line className="grid" x1={pad.left} x2={width - pad.right} y1={py(tick)} y2={py(tick)} />
                        <text className="tick" x={pad.left - 8} y={py(tick) + 4} textAnchor="end">
                            {tick * 100}%
                        </text>
                    </g>
                ))}
                {withData.map(([provision, points], seriesIndex) => {
                    const drawable = points.filter((p) => p.y !== null) as { x: number; y: number; runId: string }[]
                    const path = drawable
                        .map((point, i) => `${i === 0 ? 'M' : 'L'} ${px(point.x)} ${py(point.y)}`)
                        .join(' ')
                    return (
                        <g key={provision} className={`series series-${seriesIndex % 6}`}>
                            <path className="line" d={path} fill="none" />
                            {drawable.map((point) => (
                                <circle
                                    key={point.runId}
                                    cx={px(point.x)}
                                    cy={py(point.y)}
                                    r={4}
                                    onClick={() => onSelect(point.runId)}
                                >
                                    <title>
                                        {provision} · {percent(point.y)} · {point.runId}
                                    </title>
                                </circle>
                            ))}
                        </g>
                    )
                })}
            </svg>
            <ul className="legend">
                {withData.map(([provision], index) => (
                    <li key={provision} className={`series-${index % 6}`}>
                        <span className="swatch" /> {provision}
                    </li>
                ))}
            </ul>
            <ol className="timeline-runs">
                {ordered.map((run) => (
                    <li key={run.run_id}>
                        <button type="button" onClick={() => onSelect(run.run_id)}>
                            {timestamp(run.started_at)}
                        </button>
                        <span className="muted">
                            {run.label || run.run_id} · {run.totals.rows} rows · {usd(run.totals.cost_usd)}
                        </span>
                    </li>
                ))}
            </ol>
        </div>
    )
}
