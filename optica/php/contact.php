<?php

/*
|--------------------------------------------------------------------------
| Contact API
|--------------------------------------------------------------------------
| GET  php/contact.php
|        -> {user: {name, email} | null}, to pre-fill the form of a logged-in customer
| POST php/contact.php (JSON body)
|        {name, email, subject, message, website}
|        -> saves the message in contact_messages (the admin reads it there).
|           "website" is a hidden field only robots fill in.
|--------------------------------------------------------------------------
*/

require_once __DIR__ . '/session.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/checkout_lib.php';

const CONTACT_MAX_MESSAGES = 5;        // messages allowed ...
const CONTACT_WINDOW_SECONDS = 600;    // ... within this many seconds

function respond(array $data, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

try {

    $userId = sessionUserId($pdo);

    if ($_SERVER['REQUEST_METHOD'] === 'GET') {

        $user = null;

        if ($userId) {
            $query = $pdo->prepare("SELECT first_name, last_name, email FROM users WHERE id = ?");
            $query->execute([$userId]);
            $row = $query->fetch();

            if ($row) {
                $user = ['name' => trim($row['first_name'] . ' ' . $row['last_name']), 'email' => $row['email']];
            }
        }

        respond(['success' => true, 'user' => $user]);
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        respond(['success' => false, 'message' => 'Method not allowed.'], 405);
    }

    if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) {
        respond(['success' => false, 'message' => 'Unsupported content type.'], 415);
    }

    $input = json_decode(file_get_contents('php://input'), true);

    if (!is_array($input)) {
        throw new CartException('Invalid request.');
    }

    // Robots fill in every field. Pretend it worked, store nothing.
    if (!empty($input['website'])) {
        respond(['success' => true]);
    }

    $recent = array_filter(
        $_SESSION['contact_times'] ?? [],
        static function ($time) {
            return $time > time() - CONTACT_WINDOW_SECONDS;
        }
    );

    if (count($recent) >= CONTACT_MAX_MESSAGES) {
        throw new CartException('You have sent several messages already. Please wait a few minutes.', 429);
    }

    $name = cleanText($input['name'] ?? '', 'Name', 2, 120);
    $email = cleanText($input['email'] ?? '', 'Email', 5, 254);
    $subject = cleanText($input['subject'] ?? '', 'Subject', 3, 150);
    $message = cleanText($input['message'] ?? '', 'Message', 10, 2000);

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new CartException('Please enter a valid email address.');
    }

    $pdo->prepare(
        "INSERT INTO contact_messages (id, user_id, name, email, subject, message)
         VALUES (?, ?, ?, ?, ?, ?)"
    )->execute([newUuid(), $userId, $name, $email, $subject, $message]);

    $recent[] = time();
    $_SESSION['contact_times'] = array_values($recent);

    respond(['success' => true], 201);

} catch (CartException $e) {

    respond(['success' => false, 'message' => $e->getMessage()], $e->status);

} catch (Throwable $e) {

    error_log($e->getMessage());

    respond(['success' => false, 'message' => 'We could not send your message. Please try again.'], 500);
}
