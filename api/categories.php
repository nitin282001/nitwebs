<?php
require_once __DIR__ . '/db.php';

$pdo = getDBConnection();
ensureCategorySchema($pdo);
$method = $_SERVER['REQUEST_METHOD'];

function slugifyCategoryName($name) {
    return strtolower(preg_replace('/[^a-zA-Z0-9]+/', '-', trim($name)));
}

if ($method === 'GET') {
    $stmt = $pdo->query("SELECT * FROM page_categories ORDER BY order_index ASC, name ASC");
    $categories = $stmt->fetchAll();

    $pageStmt = $pdo->prepare("SELECT id, title, slug, status FROM dynamic_pages WHERE category_id = ? ORDER BY title ASC");
    foreach ($categories as &$cat) {
        $pageStmt->execute([$cat['id']]);
        $cat['pages'] = $pageStmt->fetchAll();
    }
    sendJSON($categories);
}

if ($method === 'POST') {
    verifyAdminToken();
    $input = json_decode(file_get_contents('php://input'), true);

    $name = trim($input['name'] ?? '');
    if (empty($name)) {
        sendJSON(["message" => "Category name is required."], 400);
    }
    $subheading = trim($input['subheading'] ?? '');
    $slug = slugifyCategoryName($name);

    try {
        $stmt = $pdo->prepare("INSERT INTO page_categories (name, slug, subheading, created_at) VALUES (?, ?, ?, NOW())");
        $stmt->execute([$name, $slug, $subheading]);
        $id = $pdo->lastInsertId();
        $getStmt = $pdo->prepare("SELECT * FROM page_categories WHERE id = ?");
        $getStmt->execute([$id]);
        $category = $getStmt->fetch();
        $category['pages'] = [];
        sendJSON($category);
    } catch (PDOException $e) {
        if ($e->getCode() == '23000' || strpos($e->getMessage(), '1062') !== false) {
            sendJSON(["message" => "A category with this name already exists."], 400);
        }
        sendJSON(["message" => "Database error: " . $e->getMessage()], 500);
    }
}

if ($method === 'PUT') {
    verifyAdminToken();
    $input = json_decode(file_get_contents('php://input'), true);
    $id = $_GET['id'] ?? $input['id'] ?? null;
    if (!$id) sendJSON(["message" => "ID is required"], 400);

    $name = trim($input['name'] ?? '');
    if (empty($name)) {
        sendJSON(["message" => "Category name is required."], 400);
    }
    $subheading = trim($input['subheading'] ?? '');
    $slug = slugifyCategoryName($name);

    try {
        $stmt = $pdo->prepare("UPDATE page_categories SET name = ?, slug = ?, subheading = ? WHERE id = ?");
        $stmt->execute([$name, $slug, $subheading, $id]);
        sendJSON(["message" => "Category updated successfully"]);
    } catch (PDOException $e) {
        if ($e->getCode() == '23000' || strpos($e->getMessage(), '1062') !== false) {
            sendJSON(["message" => "A category with this name already exists."], 400);
        }
        sendJSON(["message" => "Database error: " . $e->getMessage()], 500);
    }
}

if ($method === 'DELETE') {
    verifyAdminToken();
    $id = $_GET['id'] ?? null;
    if (!$id) sendJSON(["message" => "ID is required"], 400);

    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM dynamic_pages WHERE category_id = ?");
    $countStmt->execute([$id]);
    $affected = (int) $countStmt->fetchColumn();

    $stmt = $pdo->prepare("DELETE FROM page_categories WHERE id = ?");
    $stmt->execute([$id]);
    sendJSON(["message" => "Category deleted successfully", "pagesUncategorized" => $affected]);
}

sendJSON(["message" => "Method not allowed"], 405);
