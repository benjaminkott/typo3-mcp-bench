/** Formatting rules, in one place so every table reads the same way. */

export function percent(value: number | null | undefined, digits = 0): string {
    if (value === null || value === undefined) {
        return '—'
    }
    return `${(value * 100).toFixed(digits)}%`
}

export function deltaPercent(value: number | null | undefined): string {
    if (value === null || value === undefined) {
        return '—'
    }
    const points = value * 100
    return `${points > 0 ? '+' : ''}${points.toFixed(0)} pp`
}

export function usd(value: number | null | undefined): string {
    if (value === null || value === undefined) {
        return '—'
    }
    if (value === 0) {
        return '$0'
    }
    return value < 0.01 ? `$${value.toFixed(5)}` : `$${value.toFixed(3)}`
}

/** A total, where fractions of a cent are noise rather than precision. */
export function money(value: number | null | undefined): string {
    if (value === null || value === undefined) {
        return '—'
    }

    return `$${value.toFixed(2)}`
}

export function tokens(value: number | null | undefined): string {
    if (value === null || value === undefined) {
        return '—'
    }
    // Millions get their own step. A suite total runs to seven figures, and
    // "6666.1k" is four digits the reader has to divide before it means
    // anything.
    if (value >= 1_000_000) {
        return `${(value / 1_000_000).toFixed(1)}M`
    }

    return value >= 1000 ? `${(value / 1000).toFixed(1)}k` : String(Math.round(value))
}

export function bytes(value: number): string {
    if (value >= 1_000_000) {
        return `${(value / 1_000_000).toFixed(1)} MB`
    }
    if (value >= 1000) {
        return `${(value / 1000).toFixed(1)} kB`
    }
    return `${value} B`
}

export function duration(ms: number): string {
    if (ms < 1000) {
        return `${Math.round(ms)} ms`
    }
    const seconds = ms / 1000
    return seconds < 60 ? `${seconds.toFixed(1)} s` : `${Math.floor(seconds / 60)}m ${Math.round(seconds % 60)}s`
}

export function timestamp(iso: string): string {
    const date = new Date(iso)
    if (Number.isNaN(date.getTime())) {
        return iso
    }
    return date.toLocaleString(undefined, {
        year: 'numeric',
        month: 'short',
        day: '2-digit',
        hour: '2-digit',
        minute: '2-digit',
    })
}

/**
 * Signals whether a delta is good news, which depends on the metric: more
 * successes is better, more cost is not.
 */
export function tone(value: number | null | undefined, higherIsBetter: boolean): 'up' | 'down' | 'flat' {
    if (value === null || value === undefined || value === 0) {
        return 'flat'
    }
    const positive = value > 0
    return positive === higherIsBetter ? 'up' : 'down'
}

/**
 * Terminal colour, removed on the way to the screen.
 *
 * New rows are stripped when the ledger is written, but a run directory is a
 * committed record that is read years later — including ones written before
 * that was true. The browser renders an escape sequence as a box, so the page
 * cleans what it is given rather than trusting its age.
 */
// eslint-disable-next-line no-control-regex
const ANSI = /\u001b\[[0-9;]*[A-Za-z]/g

export function plain(text: string): string {
    return text.replace(ANSI, '')
}
