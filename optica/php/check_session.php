
<?php

require_once __DIR__ . '/session.php';

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/database.php';

// Check whether a user ID exists in the session
if (!isset($_SESSION['user_id'])) {
    echo json_encode([
        'logged_in' => false
    ]);
    exit;
}

try {

    // Verify that the user still exists and has an active account
    $query = $pdo->prepare(
        "SELECT users.id, users.first_name, users.last_name,
                users.email, roles.code AS role_code
         FROM users
         JOIN roles ON users.role_id = roles.id
         WHERE users.id = ?
         AND users.status = 'active'"
    );

    $query->execute([$_SESSION['user_id']]);
    $user = $query->fetch(PDO::FETCH_ASSOC);

    // Invalidate the session if the account is no longer active
    if (!$user) {

        $_SESSION = [];
        session_destroy();

        echo json_encode([
            'logged_in' => false
        ]);
        exit;
    }

    // Return current user information
    echo json_encode([
        'logged_in' => true,
        'user' => [
            'id' => $user['id'],
            'name' => $user['first_name'],
            'email' => $user['email'],
            'role' => $user['role_code']
        ]
    ]);

} catch (Throwable $e) {

    error_log($e->getMessage());

    http_response_code(500);

    echo json_encode([
        'logged_in' => false,
        'error' => 'Unable to verify session.'
    ]);
}

?>