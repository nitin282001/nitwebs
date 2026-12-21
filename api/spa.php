<?php
// Front controller for the React SPA. .htaccess sends every request that is
// not a real file here. For each route it:
//   1. answers with an honest HTTP status (200, or 404 for unknown routes);
//   2. writes that route's own <title>, description, canonical and robots tags
//      into the HTML, so every URL is distinct before any JavaScript runs;
//   3. puts the page's real text, built from the database, inside <div id="root">.
//
// Why (3): AI crawlers (GPTBot, ClaudeBot, PerplexityBot) read raw HTML and do
// not run JavaScript, so without it they see an empty page. React replaces the
// #root contents as soon as it mounts, so visitors see the normal app. The
// block stays visually hidden for a few seconds, which covers the time until
// React takes over, and then becomes visible for anyone browsing without JS.
//
// Fail-open by design: if the config or database is unavailable, serve the
// plain index.html with 200 rather than risk breaking or 404ing the site.

const SITE_URL = 'https://nitwebs.com';

$indexFile = __DIR__ . '/../index.html';
if (!is_file($indexFile)) {
    http_response_code(500);
    echo 'Site index not found.';
    exit;
}
$html = file_get_contents($indexFile);

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$path = rawurldecode($path);
$segments = array_values(array_filter(explode('/', trim($path, '/')), 'strlen'));

// ---------------------------------------------------------------- helpers

function e($value): string {
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

// Plain text for meta descriptions: strip tags, collapse spaces, cap at 160.
function plain($value, int $max = 160): string {
    $text = trim(preg_replace('/\s+/u', ' ', strip_tags((string) $value)));
    if (mb_strlen($text) <= $max) return $text;
    $cut = mb_substr($text, 0, $max - 1);
    $space = mb_strrpos($cut, ' ');
    return rtrim(mb_substr($cut, 0, $space ?: $max - 1), " ,.;:") . '…';
}

// Multi-line text (job descriptions etc.) as escaped paragraphs.
function paragraphs($value): string {
    $text = trim(strip_tags((string) $value));
    if ($text === '') return '';
    $out = '';
    foreach (preg_split('/\n\s*\n/u', $text) as $block) {
        $out .= '<p>' . nl2br(e(trim($block))) . '</p>';
    }
    return $out;
}

// Job requirements are stored as a JSON array string (see jobs.php); older
// rows may be plain text. Returns the items as a list of strings.
function requirementItems($raw): array {
    if (is_array($raw)) $items = $raw;
    else {
        $decoded = json_decode((string) $raw, true);
        $items = is_array($decoded) ? $decoded : preg_split('/\n+/u', (string) $raw);
    }
    return array_values(array_filter(array_map(fn($i) => trim(strip_tags((string) $i)), $items), 'strlen'));
}

function is_real_link($link): bool {
    return is_string($link) && $link !== '' && $link !== '#' && $link !== 'undefined';
}

// Pulls readable text out of a dynamic page's section JSON without knowing
// every section type: headings from title-like keys, paragraphs from text-like
// keys, skipping images, icons, links, colors and ids.
function sectionText($node, int $depth = 0): string {
    if ($depth > 6 || !is_array($node)) return '';
    static $headingKeys = ['title', 'heading', 'headline', 'name', 'question', 'q', 'label'];
    static $textKeys = ['subtitle', 'subheading', 'desc', 'description', 'text', 'content', 'body',
        'paragraph', 'paragraph1', 'paragraph2', 'answer', 'a', 'summary', 'review', 'quote', 'caption'];
    $out = '';
    foreach ($node as $key => $value) {
        if (is_array($value)) {
            $out .= sectionText($value, $depth + 1);
        } elseif (is_string($value) && trim($value) !== '' && !preg_match('#^(data:|https?://|/|\#)#', trim($value))) {
            $k = is_string($key) ? strtolower($key) : '';
            if (in_array($k, $headingKeys, true)) {
                $out .= '<h3>' . e(trim(strip_tags($value))) . '</h3>';
            } elseif (in_array($k, $textKeys, true)) {
                $out .= paragraphs($value);
            }
        }
    }
    return $out;
}

// ---------------------------------------------------------------- data

$pdo = null;
function db() {
    global $pdo;
    if ($pdo !== null) return $pdo ?: null;
    $pdo = false;
    $externalConfig = __DIR__ . '/../../nitwebs_config.php';
    $localConfig = __DIR__ . '/config.php';
    if (is_file($externalConfig)) {
        require_once $externalConfig;
    } elseif (is_file($localConfig)) {
        require_once $localConfig;
    } else {
        return null;
    }
    try {
        $pdo = new PDO(
            'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
            DB_USER,
            DB_PASS,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_TIMEOUT => 5]
        );
    } catch (Throwable $ex) {
        $pdo = false;
    }
    return $pdo ?: null;
}

function jsonRow(string $sql): array {
    $db = db();
    if (!$db) return [];
    try {
        $row = $db->query($sql)->fetch();
        $data = $row ? json_decode($row['data'] ?? '', true) : null;
        return is_array($data) ? $data : [];
    } catch (Throwable $ex) {
        return [];
    }
}

function rows(string $sql, array $params = []): array {
    $db = db();
    if (!$db) return [];
    try {
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    } catch (Throwable $ex) {
        return [];
    }
}

// Shared links block: lets crawlers discover every public page from any page.
function siteLinks(): string {
    $links = ['/' => 'Home', '/careers' => 'Careers'];
    foreach (rows("SELECT slug, title FROM dynamic_pages WHERE status = 'published' ORDER BY title") as $p) {
        $links['/' . rawurlencode($p['slug'])] = $p['title'];
    }
    $out = '<nav aria-label="Site"><ul>';
    foreach ($links as $href => $label) {
        $out .= '<li><a href="' . e($href) . '">' . e($label) . '</a></li>';
    }
    return $out . '</ul></nav>';
}

function contactBlock(): string {
    return '<section><h2>Contact Nitwebs</h2>'
        . '<p>Email: <a href="mailto:sales@nitwebs.com">sales@nitwebs.com</a> (projects) · '
        . '<a href="mailto:hr@nitwebs.com">hr@nitwebs.com</a> (careers)</p>'
        . '<p>Phone: <a href="tel:+919115556455">+91 911 555 6455</a></p>'
        . '<p>Offices: 26 A, Model Town, Ludhiana, Punjab, India · Techzone 4, Greater Noida West, Uttar Pradesh, India</p>'
        . '</section>';
}

// ---------------------------------------------------------------- routes

$status = 200;
$robots = 'index, follow';
$title = null;          // null = keep index.html's homepage tags
$description = null;
$body = '';
$extraSchema = [];
$siteText = [];         // small site_content sections inlined for the first render

$count = count($segments);

if ($count === 0) {
    // Home
    $c = jsonRow('SELECT data FROM site_content ORDER BY id DESC LIMIT 1');
    if ($c) {
        // Hand the app the live text sections up front, so a first-time
        // visitor (and Googlebot) never renders the bundled placeholder copy
        // while /api/content loads. Image-heavy sections (base64 logos,
        // showcase, industries) are megabytes, so only small ones go inline.
        foreach ($c as $k => $v) {
            $j = json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($j !== false && strlen($j) <= 20000) $siteText[$k] = $v;
        }
        $hero = $c['hero'] ?? [];
        $body .= '<header><h1>' . e($hero['title'] ?? 'Nitwebs: custom software, web and app development') . '</h1>'
            . paragraphs($hero['desc'] ?? '') . '</header>';

        $about = $c['aboutUs'] ?? [];
        if (!empty($about['title'])) {
            $body .= '<section><h2>' . e($about['title']) . '</h2>'
                . paragraphs($about['paragraph1'] ?? '') . paragraphs($about['paragraph2'] ?? '') . '</section>';
        }

        if (!empty($c['services'])) {
            $body .= '<section><h2>Services</h2>';
            foreach ($c['services'] as $s) {
                $h = e($s['title'] ?? '');
                if (is_real_link($s['link'] ?? '')) $h = '<a href="' . e($s['link']) . '">' . $h . '</a>';
                $body .= '<h3>' . $h . '</h3>' . paragraphs($s['desc'] ?? '');
            }
            $body .= '</section>';
        }

        if (!empty($c['industries'])) {
            $ih = $c['industriesHeader'] ?? [];
            $body .= '<section><h2>' . e($ih['title'] ?? 'Industries we serve') . '</h2>' . paragraphs($ih['desc'] ?? '');
            foreach ($c['industries'] as $i) {
                $h = e($i['title'] ?? '');
                if (is_real_link($i['link'] ?? '')) $h = '<a href="' . e($i['link']) . '">' . $h . '</a>';
                $body .= '<h3>' . $h . '</h3>' . paragraphs($i['desc'] ?? '');
            }
            $body .= '</section>';
        }

        if (!empty($c['process'])) {
            $body .= '<section><h2>How we work</h2><ol>';
            foreach ($c['process'] as $p) {
                $body .= '<li><strong>' . e($p['title'] ?? '') . '</strong>: ' . e(plain($p['desc'] ?? '', 400)) . '</li>';
            }
            $body .= '</ol></section>';
        }

        if (!empty($c['whyUs'])) {
            $body .= '<section><h2>Why Nitwebs</h2><ul>';
            foreach ($c['whyUs'] as $w) {
                $body .= '<li><strong>' . e($w['title'] ?? '') . '</strong>: ' . e(plain($w['desc'] ?? '', 400)) . '</li>';
            }
            $body .= '</ul></section>';
        }

        if (!empty($c['showcase'])) {
            $sh = $c['showcaseHeader'] ?? [];
            $body .= '<section><h2>' . e($sh['title'] ?? 'Our work') . '</h2>' . paragraphs($sh['desc'] ?? '');
            foreach ($c['showcase'] as $p) {
                $tags = is_array($p['tags'] ?? null) ? implode(', ', array_map('strval', $p['tags'])) : '';
                $body .= '<h3>' . e($p['title'] ?? '') . '</h3>' . paragraphs($p['desc'] ?? '')
                    . ($tags !== '' ? '<p>Technologies: ' . e($tags) . '</p>' : '');
            }
            $body .= '</section>';
        }

        if (!empty($c['testimonials'])) {
            $body .= '<section><h2>What clients say</h2>';
            foreach ($c['testimonials'] as $t) {
                $body .= '<blockquote>' . paragraphs($t['review'] ?? '')
                    . '<footer>' . e(trim(($t['name'] ?? '') . ', ' . ($t['role'] ?? ''), ', ')) . '</footer></blockquote>';
            }
            $body .= '</section>';
        }

        $faqs = array_values(array_filter($c['faqs'] ?? [], fn($f) => !empty($f['q']) && !empty($f['a'])));
        if ($faqs) {
            $body .= '<section><h2>Frequently asked questions</h2>';
            $faqSchema = [];
            foreach ($faqs as $f) {
                $body .= '<h3>' . e($f['q']) . '</h3>' . paragraphs($f['a']);
                $faqSchema[] = ['@type' => 'Question', 'name' => plain($f['q'], 300),
                    'acceptedAnswer' => ['@type' => 'Answer', 'text' => plain($f['a'], 1000)]];
            }
            $body .= '</section>';
            $extraSchema[] = ['@context' => 'https://schema.org', '@type' => 'FAQPage', 'mainEntity' => $faqSchema];
        }

        $body .= contactBlock();
    }
} elseif ($segments[0] === 'admin') {
    $robots = 'noindex, nofollow';
    $title = 'Admin Dashboard | Nitwebs';
    $description = 'Nitwebs admin console.';
} elseif ($count === 1 && $segments[0] === 'careers') {
    $title = 'Careers at Nitwebs | Software Engineering Jobs';
    $description = 'Explore software engineering and technology careers at Nitwebs. See current openings and learn how to join our product and engineering team.';
    $jobs = rows("SELECT title, slug, department, location, employment_type, summary FROM jobs WHERE status = 'open' ORDER BY posted_date DESC, id DESC");
    $body .= '<header><h1>Careers at Nitwebs</h1><p>' . e($description) . '</p></header><section><h2>Open positions</h2>';
    if ($jobs) {
        $body .= '<ul>';
        foreach ($jobs as $j) {
            $meta = implode(' · ', array_filter([$j['department'] ?? '', $j['location'] ?? '', $j['employment_type'] ?? '']));
            $body .= '<li><a href="/careers/' . e(rawurlencode($j['slug'])) . '">' . e($j['title']) . '</a>'
                . ($meta ? ' (' . e($meta) . ')' : '') . (!empty($j['summary']) ? ': ' . e(plain($j['summary'], 300)) : '') . '</li>';
        }
        $body .= '</ul>';
    } else {
        $body .= '<p>There are no open positions right now. Send your CV to <a href="mailto:hr@nitwebs.com">hr@nitwebs.com</a>.</p>';
    }
    $body .= '</section>';
} elseif ($count === 2 && $segments[0] === 'careers') {
    $job = rows('SELECT * FROM jobs WHERE slug = ? LIMIT 1', [$segments[1]])[0] ?? null;
    if ($job) {
        $closed = ($job['status'] ?? '') === 'closed';
        $requirements = requirementItems($job['requirements'] ?? '');
        if ($closed) $robots = 'noindex, nofollow';
        $title = $job['title'] . ' | Careers at Nitwebs';
        $description = plain($job['summary'] ?: $job['description'] ?: ($job['title'] . ' job opening at Nitwebs.'));
        $meta = implode(' · ', array_filter([$job['department'] ?? '', $job['location'] ?? '', $job['employment_type'] ?? '',
            $job['experience_level'] ?? '', $job['salary_range'] ?? '']));
        $body .= '<header><h1>' . e($job['title']) . '</h1>' . ($meta ? '<p>' . e($meta) . '</p>' : '') . '</header>'
            . (!empty($job['summary']) ? '<section><h2>Summary</h2>' . paragraphs($job['summary']) . '</section>' : '')
            . (!empty($job['description']) ? '<section><h2>About the role</h2>' . paragraphs($job['description']) . '</section>' : '')
            . ($requirements ? '<section><h2>Requirements</h2><ul><li>' . implode('</li><li>', array_map('e', $requirements)) . '</li></ul></section>' : '')
            . '<p><a href="/careers">See all open positions</a> · Apply on this page or email <a href="mailto:hr@nitwebs.com">hr@nitwebs.com</a>.</p>';

        if (!$closed && !empty($job['description'])) {
            $posting = [
                '@context' => 'https://schema.org',
                '@type' => 'JobPosting',
                'title' => $job['title'],
                'description' => nl2br(e(trim(strip_tags($job['description']))))
                    . ($requirements ? '<p>Requirements:</p><ul><li>' . implode('</li><li>', array_map('e', $requirements)) . '</li></ul>' : ''),
                'hiringOrganization' => ['@type' => 'Organization', 'name' => 'Nitwebs', 'sameAs' => SITE_URL . '/', 'logo' => SITE_URL . '/favicon.png'],
                'url' => SITE_URL . '/careers/' . rawurlencode($job['slug']),
            ];
            $posted = $job['posted_date'] ?? null;
            if ($posted && strtotime($posted)) $posting['datePosted'] = date('Y-m-d', strtotime($posted));
            $typeMap = ['full-time' => 'FULL_TIME', 'full time' => 'FULL_TIME', 'part-time' => 'PART_TIME', 'part time' => 'PART_TIME',
                'contract' => 'CONTRACTOR', 'internship' => 'INTERN', 'intern' => 'INTERN', 'temporary' => 'TEMPORARY'];
            $type = strtolower(trim($job['employment_type'] ?? ''));
            if (isset($typeMap[$type])) $posting['employmentType'] = $typeMap[$type];
            $location = trim($job['location'] ?? '');
            if (stripos($location, 'remote') !== false) {
                $posting['jobLocationType'] = 'TELECOMMUTE';
                $posting['applicantLocationRequirements'] = ['@type' => 'Country', 'name' => 'India'];
            } elseif ($location !== '') {
                $parts = array_map('trim', explode(',', $location));
                $address = ['@type' => 'PostalAddress', 'addressLocality' => $parts[0], 'addressCountry' => 'IN'];
                if (!empty($parts[1])) $address['addressRegion'] = $parts[1];
                $posting['jobLocation'] = ['@type' => 'Place', 'address' => $address];
            }
            $extraSchema[] = $posting;
        }
    } else {
        $status = 404;
    }
} elseif ($count === 1) {
    $page = rows('SELECT slug, title, meta_desc, status, sections FROM dynamic_pages WHERE slug = ? LIMIT 1', [$segments[0]])[0] ?? null;
    if ($page) {
        if (($page['status'] ?? '') !== 'published') $robots = 'noindex, nofollow';
        $title = $page['title'] . ' | Nitwebs';
        $description = plain($page['meta_desc'] ?: ('Explore ' . $page['title'] . ' from Nitwebs, a custom software and digital product development company.'));
        $sections = json_decode($page['sections'] ?? '[]', true);
        if (!is_array($sections)) $sections = [];
        $pageUrl = 'https://nitwebs.com/' . rawurlencode($page['slug']);

        // Service schema, tied to the Organization in index.html, for pages filed
        // under a "Services" category or whose slug ends in "-services".
        $isService = (bool) preg_match('/-services$/', $page['slug'])
            || (bool) rows("SELECT 1 FROM dynamic_pages dp JOIN page_categories pc ON pc.id = dp.category_id
                            WHERE dp.slug = ? AND LOWER(pc.name) LIKE '%service%' LIMIT 1", [$page['slug']]);
        if ($isService) {
            $offers = [];
            foreach ($sections as $s) {
                if (($s['type'] ?? '') !== 'cards') continue;
                foreach (($s['cards'] ?? []) as $card) {
                    if (empty($card['title'])) continue;
                    $offers[] = ['@type' => 'Offer', 'itemOffered' => ['@type' => 'Service',
                        'name' => plain($card['title'], 120), 'description' => plain($card['desc'] ?? '', 300)]];
                }
                break; // first cards block = what the service covers
            }
            $service = [
                '@context' => 'https://schema.org',
                '@type' => 'Service',
                '@id' => $pageUrl . '#service',
                'name' => plain($page['title'], 120),
                'serviceType' => plain($page['title'], 120),
                'description' => plain($page['meta_desc'] ?: $page['title'], 300),
                'url' => $pageUrl,
                'provider' => ['@id' => 'https://nitwebs.com/#organization'],
                'areaServed' => [['@type' => 'Country', 'name' => 'United States'], ['@type' => 'Country', 'name' => 'United Kingdom'], ['@type' => 'Place', 'name' => 'Europe'], ['@type' => 'Country', 'name' => 'Australia'], ['@type' => 'Country', 'name' => 'India']],
            ];
            if ($offers) $service['hasOfferCatalog'] = ['@type' => 'OfferCatalog', 'name' => plain($page['title'], 120), 'itemListElement' => $offers];
            $extraSchema[] = $service;
        }

        // FAQPage schema from any FAQ blocks on the page.
        $faqSchema = [];
        foreach ($sections as $s) {
            if (($s['type'] ?? '') !== 'faq') continue;
            foreach (($s['faqs'] ?? []) as $f) {
                if (empty($f['q']) || empty($f['a'])) continue;
                $faqSchema[] = ['@type' => 'Question', 'name' => plain($f['q'], 300),
                    'acceptedAnswer' => ['@type' => 'Answer', 'text' => plain($f['a'], 1000)]];
            }
        }
        if ($faqSchema) $extraSchema[] = ['@context' => 'https://schema.org', '@type' => 'FAQPage', 'mainEntity' => $faqSchema];

        $body .= '<header><h1>' . e($page['title']) . '</h1>'
            . (!empty($page['meta_desc']) ? paragraphs($page['meta_desc']) : '') . '</header>'
            . '<article>' . sectionText(is_array($sections) ? $sections : []) . '</article>'
            . contactBlock();
    } else {
        $status = 404;
    }
} else {
    $status = 404;
}

// If the database was needed but unreachable, the route lookup above found
// nothing; fail open rather than 404 a page that may well exist.
if ($status === 404 && $count >= 1 && $segments[0] !== 'admin' && db() === null) {
    $status = 200;
    $title = null;
    $description = null;
    $robots = 'index, follow';
    $body = '';
}

if ($status === 404) {
    $robots = 'noindex, nofollow';
    $title = 'Page not found | Nitwebs';
    $description = 'The requested page could not be found on Nitwebs.';
    $body = '<header><h1>Page not found</h1><p>This page does not exist. Try one of the pages below.</p></header>';
}

// ---------------------------------------------------------------- render

$canonical = SITE_URL . ($count === 0 ? '/' : '/' . implode('/', array_map('rawurlencode', $segments)));

// Replaces the content="" of one meta tag (matched by name/property), or the
// href of the canonical link, leaving the rest of the tag as written.
function setTagAttr(string $html, string $tagPattern, string $attr, string $value): string {
    return preg_replace_callback($tagPattern, function ($m) use ($attr, $value) {
        return preg_replace('/\b' . $attr . '="[^"]*"/', $attr . '="' . e($value) . '"', $m[0], 1);
    }, $html, 1);
}

if ($title !== null) {
    $html = preg_replace('#<title>.*?</title>#s', '<title>' . e($title) . '</title>', $html, 1);
    $html = setTagAttr($html, '#<meta\s[^>]*property="og:title"[^>]*>#s', 'content', $title);
    $html = setTagAttr($html, '#<meta\s[^>]*name="twitter:title"[^>]*>#s', 'content', $title);
}
if ($description !== null) {
    $html = setTagAttr($html, '#<meta\s[^>]*name="description"[^>]*>#s', 'content', $description);
    $html = setTagAttr($html, '#<meta\s[^>]*property="og:description"[^>]*>#s', 'content', $description);
    $html = setTagAttr($html, '#<meta\s[^>]*name="twitter:description"[^>]*>#s', 'content', $description);
}
$html = setTagAttr($html, '#<meta\s[^>]*name="robots"[^>]*>#s', 'content', $robots);
$html = setTagAttr($html, '#<link\s[^>]*rel="canonical"[^>]*>#s', 'href', $canonical);
$html = setTagAttr($html, '#<meta\s[^>]*property="og:url"[^>]*>#s', 'content', $canonical);

if ($extraSchema) {
    $scripts = '';
    foreach ($extraSchema as $schema) {
        $json = json_encode($schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG);
        if ($json) $scripts .= '<script type="application/ld+json">' . $json . "</script>\n";
    }
    $html = preg_replace('#</head>#', $scripts . '</head>', $html, 1);
}

if ($siteText) {
    $json = json_encode($siteText, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
    if ($json) $html = preg_replace('#</head>#', '<script>window.__NW_SITE_TEXT__=' . $json . "</script>\n</head>", $html, 1);
}

if ($body !== '' || $status === 404) {
    $prerender = '<style>#nw-prerender{visibility:hidden;animation:nw-prerender-show 0s 4s forwards;'
        . 'max-width:860px;margin:0 auto;padding:32px 20px;font:16px/1.6 system-ui,sans-serif;color:#141414}'
        . '#nw-prerender a{color:#6a2a75}@keyframes nw-prerender-show{to{visibility:visible}}</style>'
        . '<div id="nw-prerender">' . $body . siteLinks() . '</div>';
    $html = preg_replace('#<div id="root">\s*</div>#', '<div id="root">' . $prerender . '</div>', $html, 1);
}

http_response_code($status);
header('Content-Type: text/html; charset=UTF-8');
// Always revalidate the HTML shell so visitors pick up new deploys right away.
header('Cache-Control: no-cache, must-revalidate');
echo $html;
