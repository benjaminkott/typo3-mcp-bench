import { defineConfig } from 'vite'
import react from '@vitejs/plugin-react'
import { resolve, sep } from 'node:path'

/**
 * The app is static files over static JSON: the CLI writes `runs/`, the app
 * reads it. There is no backend to run, which is what lets a run directory be
 * committed, copied to a colleague, or opened in two years and still render.
 *
 * In development the runs directory is served at /data via a middleware so a
 * new sweep shows up on reload rather than on rebuild; `bench serve` does the
 * same thing in production with PHP's built-in server.
 */
export default defineConfig({
    plugins: [
        react(),
        {
            name: 'bench-runs',
            configureServer(server) {
                const runsDir = resolve(__dirname, '../runs')
                server.middlewares.use('/data', (req, res, next) => {
                    const url = decodeURIComponent((req.url ?? '/').split('?')[0])
                    const file = resolve(runsDir, '.' + url)
                    // The separator is load-bearing: a bare prefix test also
                    // accepts a sibling whose name starts with the same
                    // characters, so `…/runs-elsewhere/secret` would pass a
                    // check for `…/runs`.
                    if (file !== runsDir && !file.startsWith(runsDir + sep)) {
                        res.statusCode = 403
                        res.end('forbidden')
                        return
                    }
                    import('node:fs').then(({ readFile }) => {
                        readFile(file, (err, data) => {
                            if (err) {
                                res.statusCode = 404
                                res.setHeader('content-type', 'application/json')
                                res.end(JSON.stringify({ error: 'not found', path: url }))
                                return
                            }
                            res.setHeader('content-type', 'application/json')
                            res.setHeader('cache-control', 'no-store')
                            res.end(data)
                        })
                    }).catch(next)
                })
            },
        },
    ],
    build: {
        outDir: 'dist',
        emptyOutDir: true,
    },
})
