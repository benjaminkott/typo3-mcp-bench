import type { RunIndex, RunSummary } from './types'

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
 * A pooled table, merged by the CLI rather than here. Combining runs in the
 * browser would mean taking a median of medians, which is not a median.
 */
export function loadPool(url: string): Promise<RunSummary> {
    return getJson<RunSummary>(url)
}
