<?php
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With");
header("Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS");
header("Content-Type: application/json; charset=UTF-8");

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(200);
    exit(0);
}

// Real credentials live OUTSIDE the git-deployed directory (one level above
// public_html) so a redeploy can never delete or reset them. Local dev falls
// back to api/config.php since there is no public_html split on a laptop.
$externalConfig = __DIR__ . '/../../nitwebs_config.php';
$localConfig = __DIR__ . '/config.php';

if (file_exists($externalConfig)) {
    require_once $externalConfig;
} else if (file_exists($localConfig)) {
    require_once $localConfig;
} else {
    http_response_code(500);
    echo json_encode(["message" => "Server misconfiguration: database config not found. Contact site administrator."]);
    exit;
}

function getDBConnection() {
    static $pdo = null;
    if ($pdo === null) {
        try {
            $dsn = "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4";
            $options = [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ];
            $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
        } catch (PDOException $e) {
            http_response_code(500);
            echo json_encode(["message" => "Database connection error: " . $e->getMessage()]);
            exit;
        }
    }
    return $pdo;
}

function ensureAdminSchema($pdo) {
    static $checked = false;
    if ($checked) return;
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS `admin_users` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `username` VARCHAR(100) NOT NULL UNIQUE,
            `email` VARCHAR(255) NOT NULL DEFAULT 'admin@nitwebs.com',
            `password_hash` VARCHAR(255) NOT NULL,
            `otp_code` VARCHAR(10) DEFAULT NULL,
            `otp_expires_at` DATETIME DEFAULT NULL,
            `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $stmt = $pdo->query("SHOW COLUMNS FROM `admin_users`");
        $columns = $stmt ? $stmt->fetchAll(PDO::FETCH_COLUMN) : [];
        if (!in_array('email', $columns)) {
            $pdo->exec("ALTER TABLE `admin_users` ADD COLUMN `email` VARCHAR(255) NOT NULL DEFAULT 'admin@nitwebs.com'");
        }
        if (!in_array('otp_code', $columns)) {
            $pdo->exec("ALTER TABLE `admin_users` ADD COLUMN `otp_code` VARCHAR(10) DEFAULT NULL");
        }
        if (!in_array('otp_expires_at', $columns)) {
            $pdo->exec("ALTER TABLE `admin_users` ADD COLUMN `otp_expires_at` DATETIME DEFAULT NULL");
        }
        $checked = true;
    } catch (Exception $e) {
        // Ignore if alter table fails or db restricted
    }
}

// Adds visitor/lead-source columns to `contacts` on first use, so the live DB
// upgrades itself without a manual phpMyAdmin step. Old rows keep NULLs.
function ensureContactMetaSchema($pdo) {
    static $checked = false;
    if ($checked) return;
    $wanted = [
        'ip_address'       => "VARCHAR(45) DEFAULT NULL",
        'country'          => "VARCHAR(8) DEFAULT NULL",
        'region'           => "VARCHAR(120) DEFAULT NULL",
        'city'             => "VARCHAR(120) DEFAULT NULL",
        'user_agent'       => "VARCHAR(500) DEFAULT NULL",
        'referrer'         => "VARCHAR(500) DEFAULT NULL",
        'landing_page'     => "VARCHAR(500) DEFAULT NULL",
        'page_url'         => "VARCHAR(500) DEFAULT NULL",
        'utm_source'       => "VARCHAR(120) DEFAULT NULL",
        'utm_medium'       => "VARCHAR(120) DEFAULT NULL",
        'utm_campaign'     => "VARCHAR(120) DEFAULT NULL",
        'visitor_timezone' => "VARCHAR(64) DEFAULT NULL",
        'language'         => "VARCHAR(32) DEFAULT NULL",
    ];
    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM `contacts`");
        $columns = $stmt ? $stmt->fetchAll(PDO::FETCH_COLUMN) : [];
        foreach ($wanted as $col => $definition) {
            if (!in_array($col, $columns)) {
                $pdo->exec("ALTER TABLE `contacts` ADD COLUMN `$col` $definition");
            }
        }
        $checked = true;
    } catch (Exception $e) {
        // Never block a lead submission because of a schema check.
    }
}

// Real visitor IP. The site sits behind Cloudflare, so REMOTE_ADDR is a
// Cloudflare edge address; CF-Connecting-IP carries the visitor's own IP.
function getClientIp() {
    $candidates = [
        $_SERVER['HTTP_CF_CONNECTING_IP'] ?? '',
        $_SERVER['REMOTE_ADDR'] ?? '',
    ];
    foreach ($candidates as $ip) {
        $ip = trim($ip);
        if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP)) return $ip;
    }
    return null;
}

function ensureCategorySchema($pdo) {
    static $checked = false;
    if ($checked) return;
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS `page_categories` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `name` VARCHAR(150) NOT NULL UNIQUE,
            `slug` VARCHAR(150) NOT NULL UNIQUE,
            `subheading` VARCHAR(255) DEFAULT '',
            `order_index` INT DEFAULT 0,
            `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $stmt = $pdo->query("SHOW COLUMNS FROM `dynamic_pages`");
        $columns = $stmt ? $stmt->fetchAll(PDO::FETCH_COLUMN) : [];
        if (!in_array('category_id', $columns)) {
            $pdo->exec("ALTER TABLE `dynamic_pages` ADD COLUMN `category_id` INT DEFAULT NULL");
            try {
                $pdo->exec("ALTER TABLE `dynamic_pages` ADD CONSTRAINT `fk_dynamic_pages_category` FOREIGN KEY (`category_id`) REFERENCES `page_categories` (`id`) ON DELETE SET NULL");
            } catch (Exception $e) {
                // FK may already exist or engine may not support it here; column alone is sufficient for app logic.
            }
        }
        $checked = true;
    } catch (Exception $e) {
        // Ignore if alter table fails or db restricted
    }
}

function sendJSON($data, $statusCode = 200) {
    http_response_code($statusCode);
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function getBearerToken() {
    $headers = null;
    if (isset($_SERVER['Authorization'])) {
        $headers = trim($_SERVER['Authorization']);
    } else if (isset($_SERVER['HTTP_AUTHORIZATION'])) {
        $headers = trim($_SERVER['HTTP_AUTHORIZATION']);
    } else if (function_exists('apache_request_headers')) {
        $requestHeaders = apache_request_headers();
        $requestHeaders = array_combine(array_map('ucwords', array_keys($requestHeaders)), array_values($requestHeaders));
        if (isset($requestHeaders['Authorization'])) {
            $headers = trim($requestHeaders['Authorization']);
        }
    }
    if (!empty($headers)) {
        if (preg_match('/Bearer\s(\S+)/i', $headers, $matches)) {
            return $matches[1];
        }
    }
    return null;
}

function generateToken($username) {
    $header = json_encode(['typ' => 'JWT', 'alg' => 'HS256']);
    $payload = json_encode([
        'username' => $username,
        'iat' => time(),
        'exp' => time() + (7 * 24 * 60 * 60)
    ]);
    
    $base64UrlHeader = str_replace(['+', '/', '='], ['-', '_', ''], base64_encode($header));
    $base64UrlPayload = str_replace(['+', '/', '='], ['-', '_', ''], base64_encode($payload));
    
    $signature = hash_hmac('sha256', $base64UrlHeader . "." . $base64UrlPayload, JWT_SECRET, true);
    $base64UrlSignature = str_replace(['+', '/', '='], ['-', '_', ''], base64_encode($signature));
    
    return $base64UrlHeader . "." . $base64UrlPayload . "." . $base64UrlSignature;
}

function verifyAdminToken() {
    $token = getBearerToken();
    if (!$token) {
        sendJSON(["message" => "Access denied. Token missing."], 401);
    }
    
    $parts = explode('.', $token);
    if (count($parts) !== 3) {
        sendJSON(["message" => "Invalid token format."], 403);
    }
    
    $header = $parts[0];
    $payload = $parts[1];
    $signatureProvided = $parts[2];
    
    $secrets = array_unique([
        defined('JWT_SECRET') ? JWT_SECRET : '',
        'nitwebs_secret_key_2026',
        'nitwebs_secret_key_2026_hostinger_jwt'
    ]);

    $valid = false;
    foreach ($secrets as $secret) {
        if (empty($secret)) continue;
        $signature = hash_hmac('sha256', $header . "." . $payload, $secret, true);
        $base64UrlSignature = str_replace(['+', '/', '='], ['-', '_', ''], base64_encode($signature));
        if (hash_equals($base64UrlSignature, $signatureProvided)) {
            $valid = true;
            break;
        }
    }
    
    if (!$valid) {
        sendJSON(["message" => "Invalid token signature."], 403);
    }
    
    $payloadDecoded = base64_decode(str_replace(['-', '_'], ['+', '/'], $payload));
    $data = json_decode($payloadDecoded, true);
    if (!$data || !isset($data['exp']) || $data['exp'] < time()) {
        sendJSON(["message" => "Token expired."], 403);
    }
    
    return $data;
}

// ---------------------------------------------------------------------------
// Inline images -> files.
// The admin uploads images as base64 data URIs inside the JSON it saves, which
// made /api/content ~13 MB. These helpers write each data-URI image to
// api/uploads/content/<sha1>.<ext> (content-addressed: same image, same file)
// and put the URL in its place. Large rasters are resized to at most
// IMG_MAX_WIDTH and re-encoded as WebP when GD can do it and the result is
// smaller; otherwise the original bytes are kept.
// api/uploads is excluded from the deploy rsync, so these files persist.

const IMG_MAX_WIDTH = 1600;
const IMG_REENCODE_OVER = 150 * 1024;

function storeDataUriImage(string $uri): ?string {
    if (!preg_match('#^data:image/(png|jpe?g|gif|webp|svg\+xml);base64,(.+)$#s', $uri, $m)) return null;
    $bytes = base64_decode($m[2], true);
    if ($bytes === false || $bytes === '') return null;

    $ext = ['png' => 'png', 'jpg' => 'jpg', 'jpeg' => 'jpg', 'gif' => 'gif', 'webp' => 'webp', 'svg+xml' => 'svg'][$m[1]];
    if ($ext !== 'svg' && $ext !== 'gif' && strlen($bytes) > IMG_REENCODE_OVER) {
        $smaller = reencodeImageAsWebp($bytes);
        if ($smaller !== null) { $bytes = $smaller; $ext = 'webp'; }
    }

    $dir = __DIR__ . '/uploads/content';
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) return null;
    if (!is_file($dir . '/.htaccess')) {
        // File names are content hashes, so a file never changes: cache it hard.
        @file_put_contents($dir . '/.htaccess',
            "<FilesMatch \"\\.(php|phtml|pl|py|cgi)$\">\n  Order Allow,Deny\n  Deny from all\n</FilesMatch>\n"
            . "<IfModule mod_headers.c>\n  Header set Cache-Control \"public, max-age=31536000, immutable\"\n</IfModule>\n");
    }
    $name = sha1($bytes) . '.' . $ext;
    $path = $dir . '/' . $name;
    if (!is_file($path) && @file_put_contents($path, $bytes) === false) return null;
    return '/api/uploads/content/' . $name;
}

function reencodeImageAsWebp(string $bytes): ?string {
    if (!function_exists('imagecreatefromstring') || !function_exists('imagewebp')) return null;
    $src = @imagecreatefromstring($bytes);
    if (!$src) return null;
    $w = imagesx($src);
    $h = imagesy($src);
    if ($w > IMG_MAX_WIDTH) {
        $nh = max(1, (int) round($h * IMG_MAX_WIDTH / $w));
        $dst = imagecreatetruecolor(IMG_MAX_WIDTH, $nh);
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));
        imagecopyresampled($dst, $src, 0, 0, 0, 0, IMG_MAX_WIDTH, $nh, $w, $h);
        imagedestroy($src);
        $src = $dst;
    } else {
        if (!imageistruecolor($src)) imagepalettetotruecolor($src);
        imagealphablending($src, false);
        imagesavealpha($src, true);
    }
    ob_start();
    $ok = imagewebp($src, null, 82);
    $out = ob_get_clean();
    imagedestroy($src);
    return ($ok && $out !== '' && strlen($out) < strlen($bytes)) ? $out : null;
}

// Walks decoded JSON and swaps every data-URI image for a stored file URL.
// Returns true if anything changed. A failed write leaves the data URI as is.
function externalizeDataUris(&$value): bool {
    if (is_array($value)) {
        $changed = false;
        foreach ($value as &$v) {
            if (externalizeDataUris($v)) $changed = true;
        }
        unset($v);
        return $changed;
    }
    if (is_string($value) && strncmp($value, 'data:image/', 11) === 0) {
        $url = storeDataUriImage($value);
        if ($url !== null) { $value = $url; return true; }
    }
    return false;
}
