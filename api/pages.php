<?php
require_once __DIR__ . '/db.php';

$pdo = getDBConnection();
ensureCategorySchema($pdo);
$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    if (isset($_GET['slug'])) {
        $slug = $_GET['slug'];
        $stmt = $pdo->prepare("SELECT * FROM dynamic_pages WHERE slug = ? LIMIT 1");
        $stmt->execute([$slug]);
        $page = $stmt->fetch();
        if ($page) {
            $page['sections'] = json_decode($page['sections'] ?? '[]', true);
            sendJSON($page);
        }
        sendJSON(["message" => "Page not found"], 404);
    }

    $stmt = $pdo->query("SELECT dp.*, pc.name AS category_name FROM dynamic_pages dp LEFT JOIN page_categories pc ON dp.category_id = pc.id ORDER BY dp.updated_at DESC");
    $pages = $stmt->fetchAll();
    foreach ($pages as &$p) {
        $p['sections'] = json_decode($p['sections'] ?? '[]', true);
    }
    sendJSON($pages);
}

if ($method === 'POST') {
    verifyAdminToken();
    $input = json_decode(file_get_contents('php://input'), true);

    $title = trim($input['title'] ?? '');
    if (empty($title)) {
        sendJSON(["message" => "Page title is required."], 400);
    }

    $slug = trim($input['slug'] ?? '');
    if (empty($slug)) {
        $slug = strtolower(preg_replace('/[^a-zA-Z0-9]+/', '-', $title));
    }
    $metaDesc = trim($input['metaDesc'] ?? '');
    $metaImage = trim($input['metaImage'] ?? '');
    $status = trim($input['status'] ?? 'draft');
    $sections = json_encode($input['sections'] ?? []);
    $categoryIdRaw = $input['categoryId'] ?? $input['category_id'] ?? null;
    $categoryId = ($categoryIdRaw !== null && $categoryIdRaw !== '') ? (int) $categoryIdRaw : null;

    try {
        $stmt = $pdo->prepare("INSERT INTO dynamic_pages (slug, title, meta_desc, meta_image, status, sections, category_id, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), NOW())");
        $stmt->execute([$slug, $title, $metaDesc, $metaImage, $status, $sections, $categoryId]);
        sendJSON(["id" => $pdo->lastInsertId(), "message" => "Page created successfully"]);
    } catch (PDOException $e) {
        if ($e->getCode() == '23000' || strpos($e->getMessage(), '1062') !== false) {
            sendJSON(["message" => "A dynamic page with this title/slug already exists."], 400);
        }
        sendJSON(["message" => "Database error: " . $e->getMessage()], 500);
    }
}

if ($method === 'PUT') {
    verifyAdminToken();
    $input = json_decode(file_get_contents('php://input'), true);
    $id = $_GET['id'] ?? $input['id'] ?? null;
    if (!$id) sendJSON(["message" => "ID is required"], 400);

    $title = trim($input['title'] ?? '');
    if (empty($title)) {
        sendJSON(["message" => "Page title is required."], 400);
    }

    $slug = trim($input['slug'] ?? '');
    if (empty($slug)) {
        $slug = strtolower(preg_replace('/[^a-zA-Z0-9]+/', '-', $title));
    }
    $metaDesc = trim($input['metaDesc'] ?? '');
    $metaImage = trim($input['metaImage'] ?? '');
    $status = trim($input['status'] ?? 'draft');
    $sections = json_encode($input['sections'] ?? []);
    $categoryIdRaw = $input['categoryId'] ?? $input['category_id'] ?? null;
    $categoryId = ($categoryIdRaw !== null && $categoryIdRaw !== '') ? (int) $categoryIdRaw : null;

    try {
        $stmt = $pdo->prepare("UPDATE dynamic_pages SET title = ?, slug = ?, meta_desc = ?, meta_image = ?, status = ?, sections = ?, category_id = ?, updated_at = NOW() WHERE id = ?");
        $stmt->execute([$title, $slug, $metaDesc, $metaImage, $status, $sections, $categoryId, $id]);
        sendJSON(["message" => "Page updated successfully"]);
    } catch (PDOException $e) {
        if ($e->getCode() == '23000' || strpos($e->getMessage(), '1062') !== false) {
            sendJSON(["message" => "A dynamic page with this title/slug already exists."], 400);
        }
        sendJSON(["message" => "Database error: " . $e->getMessage()], 500);
    }
}

if ($method === 'DELETE') {
    verifyAdminToken();
    $id = $_GET['id'] ?? null;
    if (!$id) sendJSON(["message" => "ID is required"], 400);

    $stmt = $pdo->prepare("DELETE FROM dynamic_pages WHERE id = ?");
    $stmt->execute([$id]);
    sendJSON(["message" => "Page deleted successfully"]);
}

sendJSON(["message" => "Method not allowed"], 405);
