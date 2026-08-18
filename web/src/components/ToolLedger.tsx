import type { RunSummary } from '../types'
import { bytes, percent } from '../format'

/**
 * Which tools earn their place.
 *
 * A tool that never fires still costs its schema on every request of every
 * session, forever — so the list of tools that were available and never called
 * is the actionable half of this view, and it is shown even when it is empty.
 */
export function ToolLedger({ run, availableTools }: { run: RunSummary; availableTools?: string[] }) {
    const mcpTools = run.tools.filter((tool) => tool.is_mcp)
    const used = new Set(mcpTools.map((tool) => tool.short_name))
    const unused = (availableTools ?? []).filter((name) => !used.has(name))

    if (mcpTools.length === 0) {
        return <p className="empty">No MCP tool was called in this run.</p>
    }

    return (
        <>
            <div className="scroll">
                <table>
                    <thead>
                        <tr>
                            <th>Tool</th>
                            <th>Server</th>
                            <th className="num">Calls</th>
                            <th className="num">Runs</th>
                            <th className="num">Success when used</th>
                            <th className="num">Bytes returned</th>
                            <th className="num">Per call</th>
                        </tr>
                    </thead>
                    <tbody>
                        {mcpTools.map((tool) => (
                            <tr key={tool.name}>
                                <td className="mono">{tool.short_name}</td>
                                <td className="muted">{tool.server}</td>
                                <td className="num">{tool.calls}</td>
                                <td className="num">{tool.runs}</td>
                                <td className="num">{percent(tool.success_rate_when_used)}</td>
                                <td className="num">{bytes(tool.output_bytes)}</td>
                                <td className="num muted">{bytes(tool.mean_output_bytes)}</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
            {unused.length > 0 && (
                <p className="note">
                    <strong>Never called:</strong> {unused.join(', ')} — each still costs its schema on every request.
                </p>
            )}
        </>
    )
}
