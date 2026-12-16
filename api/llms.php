<?php
// /llms.txt, generated from the live database so it never goes stale.
// A plain-text summary of Nitwebs for AI tools: who we are, services,
// industries, key pages and open jobs. Served via an .htaccess rewrite.

header('Content-Type: text/plain; charset=UTF-8');
header('Cache-Control: public, max-age=3600');

const SITE_URL = 'https://nitwebs.com';

function line($value): string {
    return trim(preg_replace('/\s+/u', ' ', strip_tags((string) $value)));
}

$content = [];
$pages = [];
$jobs = [];

$externalConfig = __DIR__ . '/../../nitwebs_config.php';
$localConfig = __DIR__ . '/config.php';
if (is_file($externalConfig)) require_once $externalConfig;
elseif (is_file($localConfig)) require_once $localConfig;

if (defined('DB_HOST')) {
    try {
        $pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_TIMEOUT => 5]);
        $row = $pdo->query('SELECT data FROM site_content ORDER BY id DESC LIMIT 1')->fetch();
        $content = $row ? (json_decode($row['data'], true) ?: []) : [];
        $pages = $pdo->query("SELECT slug, title, meta_desc FROM dynamic_pages WHERE status = 'published' ORDER BY title")->fetchAll();
        $jobs = $pdo->query("SELECT slug, title, location FROM jobs WHERE status = 'open' ORDER BY id DESC")->fetchAll();
    } catch (Throwable $e) {
        // Serve the static parts below even without the database.
    }
}

$out = "# Nitwebs\n\n";
$out .= "> Nitwebs is a custom software development company in Ludhiana, Punjab, India, with a second office in Greater Noida. "
    . "We build custom software, SaaS products, web applications, mobile apps and AI automation for businesses worldwide.\n\n";

$hero = $content['hero'] ?? [];
if (!empty($hero['desc'])) $out .= line($hero['desc']) . "\n\n";
$about = $content['aboutUs'] ?? [];
foreach (['paragraph1', 'paragraph2'] as $k) {
    if (!empty($about[$k])) $out .= line($about[$k]) . "\n\n";
}

$out .= "## Contact\n\n"
    . "- Projects: sales@nitwebs.com\n"
    . "- Careers: hr@nitwebs.com\n"
    . "- Phone: +91 911 555 6455\n"
    . "- Ludhiana office: 26 A, Model Town, Ludhiana, Punjab, India\n"
    . "- Greater Noida office: Techzone 4, Greater Noida West, Uttar Pradesh, India\n"
    . "- Reviews: [Clutch](https://clutch.co/profile/nitwebs), [GoodFirms](https://www.goodfirms.co/company/nitwebs)\n\n";

if (!empty($content['services'])) {
    $out .= "## Services\n\n";
    foreach ($content['services'] as $s) {
        $out .= '- **' . line($s['title'] ?? '') . '**: ' . line($s['desc'] ?? '') . "\n";
    }
    $out .= "\n";
}

if (!empty($content['industries'])) {
    $out .= "## Industries\n\n";
    foreach ($content['industries'] as $i) {
        $out .= '- **' . line($i['title'] ?? '') . '**: ' . line($i['desc'] ?? '') . "\n";
    }
    $out .= "\n";
}

$out .= "## Pages\n\n";
$out .= "- [Home](" . SITE_URL . "/): services, work, process and contact\n";
$out .= "- [Careers](" . SITE_URL . "/careers): open positions\n";
foreach ($pages as $p) {
    $out .= '- [' . line($p['title']) . '](' . SITE_URL . '/' . rawurlencode($p['slug']) . ')'
        . (!empty($p['meta_desc']) ? ': ' . line($p['meta_desc']) : '') . "\n";
}
$out .= "\n";

if ($jobs) {
    $out .= "## Open jobs\n\n";
    foreach ($jobs as $j) {
        $out .= '- [' . line($j['title']) . '](' . SITE_URL . '/careers/' . rawurlencode($j['slug']) . ')'
            . (!empty($j['location']) ? ' (' . line($j['location']) . ')' : '') . "\n";
    }
    $out .= "\n";
}

echo $out;
