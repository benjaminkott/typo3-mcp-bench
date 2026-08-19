<?php

declare(strict_types=1);

/**
 * Router for `bench serve`.
 *
 * Three jobs: serve `/data/*` from the runs directory so results are read where
 * they are written rather than copied into the build, let the built app's own
 * assets through untouched, and fall back to index.html so client-side routes
 * survive a reload.
 */

$dist = getenv('BENCH_WEB_DIST') ?: __DIR__ . '/dist';
$runsDir = getenv('BENCH_RUNS_DIR') ?: \dirname(__DIR__) . '/runs';

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', \PHP_URL_PATH) ?: '/';
$path = rawurldecode($path);

// No traversal out of either root, whatever the request says. The trailing
// separator is load-bearing: a bare prefix test also accepts a sibling whose
// name starts with the same characters, so a request could reach
// `…/runs-elsewhere/secret` through a check for `…/runs`.
$safe = static function (string $root, string $relative): ?string {
    $candidate = realpath($root . '/' . ltrim($relative, '/'));
    $rootReal = realpath($root);

    return $candidate !== false
        && $rootReal !== false
        && str_starts_with($candidate, $rootReal . \DIRECTORY_SEPARATOR)
        && is_file($candidate)
            ? $candidate
            : null;
};

if (str_starts_with($path, '/data/')) {
    $file = $safe($runsDir, substr($path, \strlen('/data/')));
    if ($file === null) {
        http_response_code(404);
        header('Content-Type: application/json');
        echo json_encode(['error' => 'not found', 'path' => $path]);

        return true;
    }
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    readfile($file);

    return true;
}

$file = $safe($dist, $path);
if ($file !== null) {
    return false; // let the built-in server handle static assets
}

// Falling through to index.html is how a client-side route survives a reload.
// If it is not there the app was never built, and saying so beats serving an
// empty page that looks like the results failed to load.
$entry = $dist . '/index.html';
if (!is_file($entry)) {
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    echo "The results explorer has not been built.\n\n  cd web && npm install && npm run build\n";

    return true;
}

header('Content-Type: text/html; charset=utf-8');
readfile($entry);

return true;
