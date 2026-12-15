
<?php

require_once __DIR__ . '/session.php';

require_once __DIR__ . '/database.php';

header('Content-Type: application/json; charset=utf-8');

function sendResponse(bool $success, string $message, ?string $redirect = null, int $statusCode = 200): void
{
    http_response_code($statusCode);

    $response = [
        'success' => $success,
        'message' => $message
    ];

    if ($redirect !== null) {
        $response['redirect'] = $redirect;
    }

    echo json_encode($response);
    exit;
}

// Only allow POST requests
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendResponse(false, 'Invalid request method.', null, 405);
}

$action = $_POST['action'] ?? '';


// REGISTRATION
if ($action === 'register') {

    $firstName = trim($_POST['first_name'] ?? '');
    $lastName = trim($_POST['last_name'] ?? '');
    $email = strtolower(trim($_POST['email'] ?? ''));
    $phone = trim($_POST['phone'] ?? '');
    $password = $_POST['password'] ?? '';
    $confirmPassword = $_POST['confirm_password'] ?? '';

    if (mb_strlen($firstName)>100 || mb_strlen($lastName)>100 || strlen($email)>254) {
        sendResponse(false, 'Names are limited to 100 characters and email to 254.', null, 400);
    }
    if ($phone!=='' && (!preg_match('/^[+0-9 ().-]{6,30}$/D',$phone) || strlen(preg_replace('/\D/','',$phone))<6)) {
        sendResponse(false, 'Enter a phone number with at least six digits or leave it blank.', null, 400);
    }
    // Validate input
    if ($firstName === '' || $lastName === '') {
        sendResponse(false, 'Please enter your first and last name.', null, 400);
    }

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        sendResponse(false, 'Please enter a valid email address.', null, 400);
    }

    if (strlen($password) < 8) {
        sendResponse(false, 'Your password must contain at least 8 characters.', null, 400);
    }

    if ($password !== $confirmPassword) {
        sendResponse(false, 'The passwords do not match.', null, 400);
    }

    try {

        // Check if email already exists
        $checkEmail = $pdo->prepare(
            "SELECT id FROM users WHERE email = ?"
        );

        $checkEmail->execute([$email]);

        if ($checkEmail->fetch()) {
            sendResponse(false, 'An account with this email address already exists.', null, 409);
        }

        // Get customer role
        $roleQuery = $pdo->prepare(
            "SELECT id FROM roles WHERE code = 'customer'"
        );

        $roleQuery->execute();
        $role = $roleQuery->fetch(PDO::FETCH_ASSOC);

        if (!$role) {
            throw new Exception('Customer role was not found.');
        }

        // Generate UUID
        $userId = sprintf(
            '%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
            random_int(0, 0xffff),
            random_int(0, 0xffff),
            random_int(0, 0xffff),
            random_int(0, 0x0fff) | 0x4000,
            random_int(0, 0x3fff) | 0x8000,
            random_int(0, 0xffff),
            random_int(0, 0xffff),
            random_int(0, 0xffff)
        );

        // Hash password
        $passwordHash = password_hash($password, PASSWORD_DEFAULT);

        // Save user and customer profile
        $pdo->beginTransaction();

        $insertUser = $pdo->prepare(
            "INSERT INTO users
            (id, role_id, email, password_hash, first_name,
             last_name, phone, status)
            VALUES (?, ?, ?, ?, ?, ?, ?, 'active')"
        );

        $insertUser->execute([
            $userId,
            $role['id'],
            $email,
            $passwordHash,
            $firstName,
            $lastName,
            $phone !== '' ? $phone : null
        ]);

        $insertProfile = $pdo->prepare(
            "INSERT INTO customer_profiles (user_id)
            VALUES (?)"
        );

        $insertProfile->execute([$userId]);

        $pdo->commit();

        sendResponse(
            true,
            'Your account has been created successfully.',
            'login.html?registered=1'
        );

    } catch (Throwable $e) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        error_log($e->getMessage());

        sendResponse(
            false,
            'Registration failed. Please try again later.',
            null,
            500
        );
    }
}


// LOGIN
if ($action === 'login') {

    $email = strtolower(trim($_POST['email'] ?? ''));
    $password = $_POST['password'] ?? '';

    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $password === '') {
        sendResponse(false, 'Please enter a valid email address and password.', null, 400);
    }

    try {

        // Find user and role
        $query = $pdo->prepare(
            "SELECT users.id, users.email, users.password_hash,
                    users.first_name, users.last_name,
                    users.role_id, roles.code AS role_code,
                    users.status
             FROM users
             JOIN roles ON users.role_id = roles.id
             WHERE users.email = ?"
        );

        $query->execute([$email]);
        $user = $query->fetch(PDO::FETCH_ASSOC);

        // Check password and account status
        if (
            !$user ||
            !password_verify($password, $user['password_hash']) ||
            $user['status'] !== 'active'
        ) {
            sendResponse(false, 'Invalid email or password.', null, 401);
        }

        // Prevent session fixation
        session_regenerate_id(true);

        // Store user information in session
        $_SESSION['user_id'] = $user['id'];
        $_SESSION['user_email'] = $user['email'];
        $_SESSION['user_name'] = $user['first_name'];
        $_SESSION['user_role_id'] = $user['role_id'];
        $_SESSION['user_role'] = $user['role_code'];

        // Update last login
        $updateLogin = $pdo->prepare(
            "UPDATE users
             SET last_login_at = CURRENT_TIMESTAMP
             WHERE id = ?"
        );

        $updateLogin->execute([$user['id']]);

        sendResponse(
            true,
            'Login successful.',
            match ($user['role_code']) {
                'admin' => 'admin/dashboard.html',
                'optician' => 'admin/dashboard.html?section=appointments',
                'staff' => 'admin/dashboard.html?section=orders',
                default => 'index.html'
            }
        );

    } catch (Throwable $e) {

        error_log($e->getMessage());

        sendResponse(
            false,
            'Login failed. Please try again later.',
            null,
            500
        );
    }
}


// LOGOUT
if ($action === 'logout') {

    $_SESSION = [];

    // Remove the session cookie
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();

        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params['path'],
            $params['domain'],
            $params['secure'],
            $params['httponly']
        );
    }

    session_destroy();

    sendResponse(true, 'You have been logged out.', '../index.html');
}


// Unknown action
sendResponse(false, 'Invalid request.', null, 400);

?>