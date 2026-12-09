
<?php

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/database.php';

// Check if user is logged in
if (!isset($_SESSION['user_id'])) {
    header('Location: ../login.html');
    exit;
}

// Check the user's current role in the database
$query = $pdo->prepare(
    "SELECT roles.code
     FROM users
     JOIN roles ON users.role_id = roles.id
     WHERE users.id = ?
     AND users.status = 'active'"
);

$query->execute([$_SESSION['user_id']]);
$user = $query->fetch();

// Allow administrators only
if (!$user || $user['code'] !== 'admin') {
    http_response_code(403);
    exit('Access denied. Administrator privileges required.');
}

?>
