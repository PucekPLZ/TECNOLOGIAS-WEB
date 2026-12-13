<?php

require_once __DIR__ . '/../session.php';
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../database.php';

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode([
        'authorized' => false,
        'redirect' => '../login.html'
    ]);
    exit;
}

$query = $pdo->prepare(
    "SELECT users.first_name, users.last_name, roles.code AS role_code
     FROM users
     INNER JOIN roles ON users.role_id = roles.id
     WHERE users.id = ? AND users.status = 'active'"
);
$query->execute([$_SESSION['user_id']]);
$user = $query->fetch();

if (!$user || $user['role_code'] !== 'admin') {
    http_response_code(403);
    echo json_encode([
        'authorized' => false,
        'redirect' => '../index.html'
    ]);
    exit;
}

$fullName = trim($user['first_name'] . ' ' . $user['last_name']);
$_SESSION['user_name'] = $fullName;

http_response_code(200);
echo json_encode([
    'authorized' => true,
    'purchasing' => getenv('OPTICA_PURCHASING') === '1',
    'user' => [
        'name' => $fullName
    ]
]);
