import { Component, type ErrorInfo, type ReactNode } from 'react'

/**
 * The last line of defence against a blank page.
 *
 * A run directory is meant to be committed, copied to a colleague and opened
 * years later, so this app will regularly be pointed at JSON older than itself.
 * Without a boundary, one missing field somewhere deep in a table takes the
 * whole document down and the reader gets a white screen with nothing to act
 * on — the least informative failure a results explorer can produce.
 *
 * What it shows instead names the likely cause, because it is nearly always the
 * same one: data written by a different version than the page reading it.
 */
export class ErrorBoundary extends Component<{ children: ReactNode }, { error: Error | null }> {
    state: { error: Error | null } = { error: null }

    static getDerivedStateFromError(error: Error) {
        return { error }
    }

    componentDidCatch(error: Error, info: ErrorInfo) {
        // Kept for the console: the message on screen is deliberately short, and
        // the stack is what someone fixing it actually needs.
        console.error('render failed', error, info.componentStack)
    }

    render() {
        if (this.state.error === null) {
            return this.props.children
        }

        return (
            <div className="app">
                <div className="error">
                    <strong>This page could not be rendered.</strong> Usually the results on disk were written
                    by a different version of the benchmark than the app reading them —{' '}
                    <code>bench web:export --rebuild</code> regenerates every summary and the index.
                    <pre>{this.state.error.message}</pre>
                </div>
                <p>
                    <a href="#/" onClick={() => this.setState({ error: null })}>
                        Back to all runs
                    </a>
                </p>
            </div>
        )
    }
}
