import type { LedgerRow, RunIndex, RunSummary } from './types'

/**
 * Everything the app reads is a static JSON file under /data, which is the runs
 * directory as written by the CLI. No API, no state on a server — a run
 * directory is the whole record.
 */

const cache = new Map<string, unknown>()

async function getJson<T>(path: string): Promise<T> {
    const cached = cache.get(path)
    if (cached) {
        return cached as T
    }
    const response = await fetch(`/data/${path}`, { headers: { accept: 'application/json' } })
    if (!response.ok) {
        throw new Error(`${path}: ${response.status} ${response.statusText}`)
    }
    const data = (await response.json()) as T
    cache.set(path, data)
    return data
}

/**
 * Forget everything fetched so far.
 *
 * A sweep writes into the run directory while the page is open, so what is on
 * screen goes out of date without anything on it changing. Clearing on refocus
 * is the cheapest correct answer: the reader looks away, work happens, and
 * looking back shows what is there rather than what was.
 */
export function invalidate(): void {
    cache.clear()
    textCache.clear()
}

export function loadIndex(): Promise<RunIndex> {
    // Never cached: a sweep finishing while the page is open should show up on
    // reload, and the index is small.
    cache.delete('index.json')
    return getJson<RunIndex>('index.json')
}

export function loadRun(runId: string): Promise<RunSummary> {
    return getJson<RunSummary>(`${runId}/summary.json`)
}

/**
 * A suite result, merged by the CLI rather than here. Combining submissions in
 * the browser would mean taking a median of medians, which is not a median.
 */
export function loadSuite(url: string): Promise<RunSummary> {
    return getJson<RunSummary>(url)
}

/**
 * The raw ledger: one line per graded attempt, exactly as the runner appended
 * it. Read rather than summarised, because the detail a reader wants when a
 * verdict looks wrong — which check failed, and what it said — is the part a
 * summary throws away.
 */
export async function loadLedger(runId: string): Promise<LedgerRow[]> {
    const text = await getText(`${runId}/ledger.jsonl`)

    return text
        .split('\n')
        .filter((line) => line.trim() !== '')
        .map((line) => JSON.parse(line) as LedgerRow)
}

/** An answer or an oracle: text files beside the ledger, fetched as written. */
export async function getText(path: string): Promise<string> {
    const cached = textCache.get(path)
    if (cached !== undefined) {
        return cached
    }
    const response = await fetch(`/data/${path}`)
    if (!response.ok) {
        throw new Error(`${path}: ${response.status} ${response.statusText}`)
    }
    const text = await response.text()
    textCache.set(path, text)

    return text
}

const textCache = new Map<string, string>()
