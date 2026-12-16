<?php
// Front controller for the React SPA. .htaccess sends every request that is
// not a real file here, so the server can answer with an honest HTTP status:
// 200 for routes that exist, 404 for everything else. The response body is
// always the same index.html, so the app renders exactly as before; only the
// status code (what Google and other crawlers see) changes.
//
// Fail-open by design: if the config or database is unavailable, answer 200
// rather than risk returning 404 for the whole site.

$indexFile = __DIR__ . '/../index.html';
if (!is_file($indexFile)) {
    http_response_code(500);
    echo 'Site index not found.';
    exit;
}

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$path = rawurldecode($path);
$segments = array_values(array_filter(explode('/', trim($path, '/')), 'strlen'));

function nitwebs_route_exists(array $segments): bool {
    $count = count($segments);

    // Static app routes.
    if ($count === 0) return true;                                  // /
    if ($segments[0] === 'admin') return true;                      // /admin and its sub-paths
    if ($count === 1 && $segments[0] === 'careers') return true;    // /careers

    // Database-backed routes: /careers/{job-slug} and /{page-slug}.
    $isJob = ($count === 2 && $segments[0] === 'careers');
    $isPage = ($count === 1);
    if (!$isJob && !$isPage) return false;

    $externalConfig = __DIR__ . '/../../nitwebs_config.php';
    $localConfig = __DIR__ . '/config.php';
    if (is_file($externalConfig)) {
        require_once $externalConfig;
    } elseif (is_file($localConfig)) {
        require_once $localConfig;
    } else {
        return true; // fail open
    }

    try {
        $pdo = new PDO(
            'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
            DB_USER,
            DB_PASS,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]
        );
        if ($isJob) {
            $stmt = $pdo->prepare('SELECT 1 FROM jobs WHERE slug = ? LIMIT 1');
            $stmt->execute([$segments[1]]);
        } else {
            $stmt = $pdo->prepare('SELECT 1 FROM dynamic_pages WHERE slug = ? LIMIT 1');
            $stmt->execute([$segments[0]]);
        }
        return (bool) $stmt->fetchColumn();
    } catch (Throwable $e) {
        return true; // fail open
    }
}

http_response_code(nitwebs_route_exists($segments) ? 200 : 404);
header('Content-Type: text/html; charset=UTF-8');
// Always revalidate the HTML shell so visitors pick up new deploys right away.
header('Cache-Control: no-cache, must-revalidate');
readfile($indexFile);
