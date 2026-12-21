<?php
require_once __DIR__ . '/mailer.php';

$pdo = getDBConnection();
ensureContactMetaSchema($pdo);
$method = $_SERVER['REQUEST_METHOD'];

// Trim, cap length, and turn empty strings into NULL for the meta columns.
function contactMeta($value, $max = 500) {
    if (!is_string($value)) return null;
    $value = trim(strip_tags($value));
    if ($value === '') return null;
    return mb_substr($value, 0, $max);
}

if ($method === 'GET') {
    verifyAdminToken();
    $stmt = $pdo->query("SELECT * FROM contacts ORDER BY created_at DESC");
    sendJSON($stmt->fetchAll());
}

if ($method === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true);
    if (!$input) $input = $_POST;

    $name = trim($input['name'] ?? '');
    $company = trim($input['company'] ?? '');
    $email = trim($input['email'] ?? '');
    $phone = trim($input['phone'] ?? '');
    $projectType = trim($input['projectType'] ?? '');
    $subject = trim($input['subject'] ?? 'New Website Inquiry');
    $budget = trim($input['budget'] ?? '');
    $message = trim($input['message'] ?? '');

    if (empty($email) || empty($name)) {
        sendJSON(["message" => "Name and email are required."], 400);
    }

    // Server-side facts (not supplied by the visitor's browser). Location comes
    // from Cloudflare: country is always sent; city/region only once
    // "Add visitor location headers" is enabled in Cloudflare (Rules →
    // Transform Rules → Managed Transforms).
    $ip = getClientIp();
    $country = contactMeta($_SERVER['HTTP_CF_IPCOUNTRY'] ?? '', 8);
    if (in_array($country, ['XX', 'T1'], true)) $country = null; // unknown / Tor
    $region = contactMeta($_SERVER['HTTP_CF_REGION'] ?? '', 120);
    $city = contactMeta($_SERVER['HTTP_CF_IPCITY'] ?? '', 120);
    $userAgent = contactMeta($_SERVER['HTTP_USER_AGENT'] ?? '', 500);

    // Lead-source details captured by the site in the visitor's browser.
    $meta = is_array($input['meta'] ?? null) ? $input['meta'] : [];
    $referrer = contactMeta($meta['referrer'] ?? '');
    $landingPage = contactMeta($meta['landingPage'] ?? '');
    $pageUrl = contactMeta($meta['pageUrl'] ?? '');
    $utmSource = contactMeta($meta['utmSource'] ?? '', 120);
    $utmMedium = contactMeta($meta['utmMedium'] ?? '', 120);
    $utmCampaign = contactMeta($meta['utmCampaign'] ?? '', 120);
    $timezone = contactMeta($meta['timezone'] ?? '', 64);
    $language = contactMeta($meta['language'] ?? '', 32);

    $stmt = $pdo->prepare("INSERT INTO contacts (name, company, email, phone, project_type, subject, budget, message,
        ip_address, country, region, city, user_agent, referrer, landing_page, page_url,
        utm_source, utm_medium, utm_campaign, visitor_timezone, language, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())");
    $stmt->execute([$name, $company, $email, $phone, $projectType, $subject, $budget, $message,
        $ip, $country, $region, $city, $userAgent, $referrer, $landingPage, $pageUrl,
        $utmSource, $utmMedium, $utmCampaign, $timezone, $language]);

    $location = implode(', ', array_filter([$city, $region, $country]));
    $source = $utmSource
        ? trim("$utmSource / $utmMedium" . ($utmCampaign ? " ($utmCampaign)" : ''), ' /')
        : ($referrer ?: 'Direct / unknown');

    $to = "info@nitwebs.com";
    $body = "New Contact Inquiry:\n\nName: $name\nCompany: $company\nEmail: $email\nPhone: $phone\nProject Type: $projectType\nBudget: $budget\n\nMessage:\n$message\n"
        . "\n--- Visitor details ---\n"
        . "Location: " . ($location ?: 'Unknown') . "\n"
        . "IP: " . ($ip ?: 'Unknown') . "\n"
        . "Source: $source\n"
        . "Landing page: " . ($landingPage ?: '-') . "\n"
        . "Submitted from: " . ($pageUrl ?: '-') . "\n"
        . "Timezone: " . ($timezone ?: '-') . "\n"
        . "Browser: " . ($userAgent ?: '-') . "\n";
    sendAppMail($to, "Nitwebs Inquiry: $subject", $body, $pdo, $email);

    sendJSON(["message" => "Submission received successfully"]);
}

if ($method === 'DELETE') {
    verifyAdminToken();
    // Accept /api/contact?id=5 or /api/contact/5
    $id = $_GET['id'] ?? null;
    if (!$id) {
        $path = trim(parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?? '', '/');
        $last = basename($path);
        if (ctype_digit($last)) $id = $last;
    }
    if (!$id || !ctype_digit((string) $id)) sendJSON(["message" => "Valid inquiry ID is required"], 400);

    $stmt = $pdo->prepare("DELETE FROM contacts WHERE id = ?");
    $stmt->execute([(int) $id]);
    if ($stmt->rowCount() === 0) sendJSON(["message" => "Inquiry not found"], 404);
    sendJSON(["message" => "Inquiry deleted"]);
}

sendJSON(["message" => "Method not allowed"], 405);
