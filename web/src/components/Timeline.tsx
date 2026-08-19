import type { IndexEntry } from '../types'
import { percent, timestamp, usd } from '../format'

/**
 * Success over time, per arm.
 *
 * This is the view the within-run control arm cannot give: a control arm says
 * whether a provision helps today, a time series says whether the project is
 * getting better.
 *
 * The unit is the arm and not the provision, because an arm is what is
 * comparable across runs. Keying by provision puts every model that ran it on
 * the same x, and a line drawn through them is a vertical stroke between two
 * different models presented as a change over time.
 *
 * A line is also broken wherever the fingerprint changes. Two runs that asked
 * different cases, or ran against a different fixture or target, are not two
 * points on one curve — the same rule that decides whether their rows may be
 * merged decides whether they may be joined.
 *
 * Drawn as inline SVG rather than a chart library, because the page has to work
 * from a file:// copy of a run directory with nothing installed.
 */

type Point = { x: number; y: number | null; runId: string; print: string | null }

export function Timeline({ runs, onSelect }: { runs: IndexEntry[]; onSelect: (runId: string) => void }) {
    const ordered = [...runs].reverse()
    const series = new Map<string, { label: string; points: Point[] }>()

    ordered.forEach((run, index) => {
        run.arms.forEach((arm) => {
            const entry = series.get(arm.id) ?? { label: `${arm.provision} · ${arm.model}`, points: [] }
            entry.points.push({
                x: index,
                y: arm.success_rate,
                runId: run.run_id,
                print: run.fingerprint?.digest ?? null,
            })
            series.set(arm.id, entry)
        })
    })

    // Only arms that were graded twice against the same cases. An arm measured
    // once is a point with nothing to compare to: it cannot show a trend, and
    // it costs a legend row — a page of shakedowns would be fifteen labels
    // under four dots.
    const withTrend = [...series.entries()]
        .map(([armId, entry]) => ({ armId, label: entry.label, segments: comparable(entry.points) }))
        .filter((entry) => entry.segments.length > 0)

    if (withTrend.length === 0) {
        return (
            <p className="empty">
                Nothing to plot yet. A trend needs one arm measured in two runs that asked the same cases —
                {ordered.length === 1
                    ? ' only one run is recorded so far.'
                    : ' every run so far is the only one of its kind, or their fingerprints differ.'}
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
            <svg viewBox={`0 0 ${width} ${height}`} role="img" aria-label="Success rate over time, per arm">
                {[0, 0.25, 0.5, 0.75, 1].map((tick) => (
                    <g key={tick}>
                        <line className="grid" x1={pad.left} x2={width - pad.right} y1={py(tick)} y2={py(tick)} />
                        <text className="tick" x={pad.left - 8} y={py(tick) + 4} textAnchor="end">
                            {tick * 100}%
                        </text>
                    </g>
                ))}
                {withTrend.map((entry, seriesIndex) => (
                    <g key={entry.armId} className={`series series-${seriesIndex % 6}`}>
                        {entry.segments.map((segment, i) => (
                            <path
                                key={i}
                                className="line"
                                d={segment.map((p, j) => `${j === 0 ? 'M' : 'L'} ${px(p.x)} ${py(p.y)}`).join(' ')}
                                fill="none"
                            />
                        ))}
                        {entry.segments.flat().map((point) => (
                            <circle key={point.runId} cx={px(point.x)} cy={py(point.y)} r={4} onClick={() => onSelect(point.runId)}>
                                <title>
                                    {entry.label} · {percent(point.y)} · {point.runId}
                                </title>
                            </circle>
                        ))}
                    </g>
                ))}
            </svg>
            <ul className="legend">
                {withTrend.map((entry, index) => (
                    <li key={entry.armId} className={`series-${index % 6}`}>
                        <span className="swatch" /> {entry.label}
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

/**
 * Runs of points that may honestly be joined by a line: graded, consecutive,
 * and measured against the same cases, fixture and target.
 */
function comparable(points: Point[]): (Point & { y: number })[][] {
    const segments: (Point & { y: number })[][] = []
    let current: (Point & { y: number })[] = []

    for (const point of points) {
        if (point.y === null) {
            // An ungraded run is a hole, not a shortcut across it.
            if (current.length > 1) {
                segments.push(current)
            }
            current = []
            continue
        }
        const previous = current[current.length - 1]
        if (previous && previous.print !== point.print) {
            if (current.length > 1) {
                segments.push(current)
            }
            current = []
        }
        current.push({ ...point, y: point.y })
    }
    if (current.length > 1) {
        segments.push(current)
    }

    return segments
}
