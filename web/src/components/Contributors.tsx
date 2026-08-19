import type { Contributor } from '../types'
import { timestamp } from '../format'

/**
 * Who is behind a pooled table.
 *
 * Coverage in a pool is expected to be sparse and uneven — one contributor
 * fills the Opus column, another the free tier, a third submits only one tool.
 * That is the design, but it means a pooled row can rest on a single
 * submission, and a reader has to be able to see which. The machine is named
 * for the same reason: two rows under one arm id recorded on two machines are
 * the strongest evidence the arm is reproducible, and the only way to notice
 * that they are not.
 */
export function Contributors({ contributors, onSelect }: { contributors: Contributor[]; onSelect: (runId: string) => void }) {
    if (contributors.length === 0) {
        return null
    }

    return (
        <div className="scroll">
            <table>
                <thead>
                    <tr>
                        <th>Run</th>
                        <th>Recorded on</th>
                        <th>Models</th>
                        <th>Provisions</th>
                        <th>Tools at</th>
                    </tr>
                </thead>
                <tbody>
                    {contributors.map((contributor) => (
                        <tr key={contributor.run_id} className="clickable" onClick={() => onSelect(contributor.run_id)}>
                            <td>
                                <div className="arm-name">
                                    <button
                                        type="button"
                                        className="row-link"
                                        onClick={(event) => {
                                            event.stopPropagation()
                                            onSelect(contributor.run_id)
                                        }}
                                    >
                                        {contributor.label || contributor.run_id}
                                    </button>
                                </div>
                                <div className="arm-meta">{timestamp(contributor.started_at)}</div>
                            </td>
                            <td className="muted">{contributor.host ?? '—'}</td>
                            <td className="muted wrap">{contributor.models.join(', ') || '—'}</td>
                            <td className="muted wrap">{contributor.provisions.join(', ') || '—'}</td>
                            <td className="muted wrap">{contributor.subjects.join(', ') || '—'}</td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    )
}
