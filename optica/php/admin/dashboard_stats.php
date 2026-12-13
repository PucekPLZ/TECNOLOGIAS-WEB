<?php

require_once __DIR__ . '/../session.php';
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../database.php';

// Check administrator access
if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false]);
    exit;
}

$accessQuery = $pdo->prepare(
    "SELECT roles.code
     FROM users
     INNER JOIN roles ON users.role_id = roles.id
     WHERE users.id = ?
     AND users.status = 'active'"
);

$accessQuery->execute([$_SESSION['user_id']]);
$user = $accessQuery->fetch();

if (!$user || $user['code'] !== 'admin') {
    http_response_code(403);
    echo json_encode(['success' => false]);
    exit;
}

try {
    $query = $pdo->query("SELECT COUNT(*) FROM products");
    $totalProducts = (int) $query->fetchColumn();

    echo json_encode([
        'success' => true,
        'total_products' => $totalProducts
    ]);

} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Unable to load dashboard statistics.'
    ]);
}

?>