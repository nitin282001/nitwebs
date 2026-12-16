<?php
require_once __DIR__ . '/db.php';

header('Content-Type: application/xml; charset=UTF-8', true);

$baseUrl = 'https://nitwebs.com';
$urls = [
    ['loc' => $baseUrl . '/', 'lastmod' => null],
    ['loc' => $baseUrl . '/careers', 'lastmod' => null],
];

$pdo = getDBConnection();

$pages = $pdo->query("SELECT slug, updated_at FROM dynamic_pages WHERE status = 'published'")->fetchAll();
foreach ($pages as $page) {
    $urls[] = [
        'loc' => $baseUrl . '/' . rawurlencode($page['slug']),
        'lastmod' => $page['updated_at'] ? gmdate('c', strtotime($page['updated_at'])) : null,
    ];
}

$jobs = $pdo->query("SELECT slug FROM jobs WHERE status = 'open'")->fetchAll();
foreach ($jobs as $job) {
    $urls[] = ['loc' => $baseUrl . '/careers/' . rawurlencode($job['slug']), 'lastmod' => null];
}

echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
foreach ($urls as $url) {
    echo "  <url>\n";
    echo '    <loc>' . htmlspecialchars($url['loc'], ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</loc>' . "\n";
    if ($url['lastmod']) {
        echo '    <lastmod>' . htmlspecialchars($url['lastmod'], ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</lastmod>' . "\n";
    }
    echo "  </url>\n";
}
echo '</urlset>' . "\n";
