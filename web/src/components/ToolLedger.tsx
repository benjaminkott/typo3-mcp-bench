import type { RunSummary, ToolSummary } from '../types'
import { percent, tokens } from '../format'

/**
 * Which tools earn their place, one server at a time.
 *
 * Grouped rather than listed flat, because a suite result can hold several
 * packages at once and a single list would put one server's tools next to
 * another's under one "success when used" column. That column is only
 * meaningful within the set of arms that had the tool available, so the
 * grouping is not presentation — it is what keeps the number readable.
 *
 * Tool names belong to whoever wrote the server and are shown as they came
 * back. Nothing here is a list this repository maintains.
 *
 * A tool's size is what it added to the context, not what it returned. Bytes
 * are what crossed the wire; tokens are what the run paid, and the two come
 * apart entirely for anything that reaches the context by another route — a
 * call answering "done" in ten bytes can cost thousands.
 *
 * Skills get their own table and no byte columns. A harness starts every skill
 * through one generic tool and answers it with a short acknowledgement, putting
 * the skill's own text into the context instead — so bytes returned reads as
 * near zero for the most expensive thing a run can do, and showing it beside
 * the servers would invite a comparison it cannot carry.
 */
export function ToolLedger({ run }: { run: RunSummary }) {
    const mcpTools = run.tools.filter((tool) => tool.is_mcp)
    const skills = run.tools.filter((tool) => tool.is_skill)
    if (mcpTools.length === 0 && skills.length === 0) {
        return <p className="empty">No MCP tool and no skill was called in this run.</p>
    }

    const servers = new Map<string, ToolSummary[]>()
    for (const tool of mcpTools) {
        const server = tool.server ?? 'unnamed server'
        servers.set(server, [...(servers.get(server) ?? []), tool])
    }

    return (
        <>
            {[...servers.entries()].map(([server, tools]) => (
                <section key={server} className="ledger-group">
                    <h3>
                        {server}
                        <span className="muted">
                            {' '}
                            · {tools.length} tool{tools.length === 1 ? '' : 's'} fired ·{' '}
                            {tools.reduce((total, tool) => total + tool.calls, 0)} calls
                        </span>
                    </h3>
                    <div className="scroll">
                        <table>
                            <thead>
                                <tr>
                                    <th>Tool</th>
                                    <th className="num">Calls</th>
                                    <th className="num">Runs</th>
                                    <th className="num">Arms</th>
                                    <th className="num">Success when used</th>
                                    <th className="num">Context added</th>
                                    <th className="num">Per call</th>
                                </tr>
                            </thead>
                            <tbody>
                                {tools.map((tool) => (
                                    <tr key={tool.name}>
                                        <td className="mono">{tool.short_name}</td>
                                        <td className="num">{tool.calls}</td>
                                        <td className="num">{tool.runs}</td>
                                        <td className="num" title={tool.arms.join(', ')}>
                                            {tool.arms.length}
                                        </td>
                                        <td className="num">{percent(tool.success_rate_when_used)}</td>
                                        <td className="num">{tokens(tool.context_tokens)}</td>
                                        <td className="num muted">{tokens(tool.mean_context_tokens)}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </section>
            ))}
            {skills.length > 0 && (
                <section className="ledger-group">
                    <h3>
                        skills
                        <span className="muted">
                            {' '}
                            · {skills.length} skill{skills.length === 1 ? '' : 's'} loaded ·{' '}
                            {skills.reduce((total, skill) => total + skill.calls, 0)} calls
                        </span>
                    </h3>
                    <div className="scroll">
                        <table>
                            <thead>
                                <tr>
                                    <th>Skill</th>
                                    <th className="num">Calls</th>
                                    <th className="num">Runs</th>
                                    <th className="num">Arms</th>
                                    <th className="num">Success when used</th>
                                    <th className="num">Context added</th>
                                    <th className="num">Per call</th>
                                </tr>
                            </thead>
                            <tbody>
                                {skills.map((skill) => (
                                    <tr key={`skill:${skill.skill}`}>
                                        <td className="mono">{skill.short_name}</td>
                                        <td className="num">{skill.calls}</td>
                                        <td className="num">{skill.runs}</td>
                                        <td className="num" title={skill.arms.join(', ')}>
                                            {skill.arms.length}
                                        </td>
                                        <td className="num">{percent(skill.success_rate_when_used)}</td>
                                        <td className="num">{tokens(skill.context_tokens)}</td>
                                        <td className="num muted">{tokens(skill.mean_context_tokens)}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </section>
            )}
            <p className="note">
                Only tools that fired. What a server offers and never uses is not in a run record — it is
                observed by <code>bench mcp:inspect</code>, and its cost by <code>bench tax</code>, because a
                tool nobody calls still ships its schema on every request.
            </p>
        </>
    )
}
