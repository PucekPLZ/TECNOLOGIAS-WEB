<?php

/*
|--------------------------------------------------------------------------
| Customer Account API (logged-in users only)
|--------------------------------------------------------------------------
| GET  php/account.php
|        -> user info, customer profile/preferences, saved addresses, stores
| POST php/account.php (JSON body)
|        -> update_profile | change_password | update_preferences
|        -> save_address | delete_address | set_default_address
|--------------------------------------------------------------------------
*/

require_once __DIR__ . '/session.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/checkout_lib.php';

function respond(array $data, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function requireLoggedInUserId(PDO $pdo): string
{
    $userId = sessionUserId($pdo);
    if (!$userId) {
        throw new CartException('Please log in to manage your account.', 401);
    }
    return $userId;
}

function cleanUuidOrThrow($value, string $label = 'Invalid identifier.'): string
{
    if (!is_string($value) || !preg_match('/^[0-9a-f-]{36}$/', $value)) {
        throw new CartException($label);
    }
    return $value;
}

function loadAccountSnapshot(PDO $pdo, string $userId): array
{
    $userQuery = $pdo->prepare(
        "SELECT u.id, u.first_name, u.last_name, u.email, u.phone, r.code AS role_code
         FROM users u
         JOIN roles r ON r.id = u.role_id
         WHERE u.id = ?"
    );
    $userQuery->execute([$userId]);
    $user = $userQuery->fetch();

    $profileQuery = $pdo->prepare(
        "SELECT birth_date, marketing_opt_in, preferred_store_id, preferred_contact,
                appointment_reminders, notes
         FROM customer_profiles
         WHERE user_id = ?"
    );
    $profileQuery->execute([$userId]);
    $profile = $profileQuery->fetch() ?: [
        'birth_date' => null,
        'marketing_opt_in' => 0,
        'preferred_store_id' => null,
        'preferred_contact' => 'email',
        'appointment_reminders' => 1,
        'notes' => null
    ];

    $addressQuery = $pdo->prepare(
        "SELECT id, label, recipient_name, phone, street, street_extra, city,
                region, postal_code, country_code, is_default
         FROM addresses
         WHERE user_id = ?
         ORDER BY is_default DESC, created_at DESC"
    );
    $addressQuery->execute([$userId]);

    $stores = $pdo->query(
        "SELECT id, name, street, city FROM stores WHERE active = 1 ORDER BY name"
    )->fetchAll();

    return [
        'user' => [
            'id' => $user['id'],
            'first_name' => $user['first_name'],
            'last_name' => $user['last_name'],
            'email' => $user['email'],
            'phone' => $user['phone'],
            'role' => $user['role_code']
        ],
        'profile' => [
            'birth_date' => $profile['birth_date'],
            'marketing_opt_in' => (bool)$profile['marketing_opt_in'],
            'preferred_store_id' => $profile['preferred_store_id'] !== null ? (int)$profile['preferred_store_id'] : null,
            'preferred_contact' => $profile['preferred_contact'] ?: 'email',
            'appointment_reminders' => (bool)$profile['appointment_reminders'],
            'notes' => $profile['notes']
        ],
        'addresses' => array_map(static function (array $a): array {
            $a['is_default'] = (bool)$a['is_default'];
            return $a;
        }, $addressQuery->fetchAll()),
        'stores' => $stores,
        'countries' => SHIPPING_COUNTRIES,
        'payment_options' => [
            'methods' => PAYMENT_METHODS,
            'demo_mode' => PAYMENT_DEMO_MODE
        ]
    ];
}

try {
    $method = $_SERVER['REQUEST_METHOD'];

    if ($method === 'GET') {
        $userId = requireLoggedInUserId($pdo);
        respond(['success' => true] + loadAccountSnapshot($pdo, $userId));
    }

    if ($method !== 'POST') {
        respond(['success' => false, 'message' => 'Method not allowed.'], 405);
    }

    if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) {
        respond(['success' => false, 'message' => 'Unsupported content type.'], 415);
    }

    $userId = requireLoggedInUserId($pdo);
    $input = json_decode(file_get_contents('php://input'), true);

    if (!is_array($input)) {
        throw new CartException('Invalid request.', 400);
    }

    $action = $input['action'] ?? '';

    if ($action === 'update_profile') {
        $firstName = cleanText($input['first_name'] ?? '', 'First name', 1, 100);
        $lastName = cleanText($input['last_name'] ?? '', 'Last name', 1, 100);
        $email = strtolower((string)cleanText($input['email'] ?? '', 'Email', 5, 254));
        $phone = cleanText($input['phone'] ?? '', 'Phone', 6, 30, false);

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new CartException('Please enter a valid email address.');
        }

        if ($phone !== null && !preg_match('/^[0-9 +().-]{6,30}$/', $phone)) {
            throw new CartException('Please enter a valid phone number.');
        }

        $dup = $pdo->prepare("SELECT id FROM users WHERE email = ? AND id <> ?");
        $dup->execute([$email, $userId]);
        if ($dup->fetchColumn()) {
            throw new CartException('Another account already uses this email address.', 409);
        }

        $pdo->prepare(
            "UPDATE users SET first_name = ?, last_name = ?, email = ?, phone = ? WHERE id = ?"
        )->execute([$firstName, $lastName, $email, $phone, $userId]);

        $_SESSION['user_name'] = $firstName;
        $_SESSION['user_email'] = $email;

        respond(['success' => true, 'message' => 'Personal details updated.'] + loadAccountSnapshot($pdo, $userId));
    }

    if ($action === 'change_password') {
        $currentPassword = (string)($input['current_password'] ?? '');
        $newPassword = (string)($input['new_password'] ?? '');
        $confirmPassword = (string)($input['confirm_password'] ?? '');

        if ($currentPassword === '' || $newPassword === '') {
            throw new CartException('Please enter your current and new passwords.');
        }

        if (strlen($newPassword) < 8) {
            throw new CartException('Your new password must contain at least 8 characters.');
        }

        if ($newPassword !== $confirmPassword) {
            throw new CartException('The new passwords do not match.');
        }

        $pwQuery = $pdo->prepare("SELECT password_hash FROM users WHERE id = ?");
        $pwQuery->execute([$userId]);
        $hash = (string)$pwQuery->fetchColumn();

        if (!password_verify($currentPassword, $hash)) {
            throw new CartException('Your current password is incorrect.', 403);
        }

        $newHash = password_hash($newPassword, PASSWORD_DEFAULT);
        $pdo->prepare("UPDATE users SET password_hash = ? WHERE id = ?")->execute([$newHash, $userId]);

        respond(['success' => true, 'message' => 'Password updated successfully.']);
    }

    if ($action === 'update_preferences') {
        $birthDateRaw = trim((string)($input['birth_date'] ?? ''));
        $birthDate = null;

        if ($birthDateRaw !== '') {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $birthDateRaw)) {
                throw new CartException('Please enter a valid birth date (YYYY-MM-DD).');
            }
            $dt = DateTimeImmutable::createFromFormat('Y-m-d', $birthDateRaw);
            if (!$dt || $dt->format('Y-m-d') !== $birthDateRaw || $dt > new DateTimeImmutable('today')) {
                throw new CartException('Please enter a valid birth date in the past.');
            }
            $birthDate = $birthDateRaw;
        }

        $preferredStoreId = $input['preferred_store_id'] ?? null;
        if ($preferredStoreId === '' || $preferredStoreId === null) {
            $preferredStoreId = null;
        } else {
            $preferredStoreId = filter_var($preferredStoreId, FILTER_VALIDATE_INT);
            if (!$preferredStoreId) {
                throw new CartException('Invalid preferred store.');
            }
            $storeCheck = $pdo->prepare("SELECT id FROM stores WHERE id = ? AND active = 1");
            $storeCheck->execute([$preferredStoreId]);
            if (!$storeCheck->fetchColumn()) {
                throw new CartException('Selected preferred store is not available.');
            }
        }

        $preferredContact = (string)($input['preferred_contact'] ?? 'email');
        if (!in_array($preferredContact, ['email', 'phone', 'sms'], true)) {
            throw new CartException('Invalid contact preference.');
        }

        $marketingOptIn = !empty($input['marketing_opt_in']) ? 1 : 0;
        $reminders = !empty($input['appointment_reminders']) ? 1 : 0;
        $notes = cleanText($input['notes'] ?? '', 'Notes', 1, 500, false);

        $exists = $pdo->prepare("SELECT user_id FROM customer_profiles WHERE user_id = ?");
        $exists->execute([$userId]);

        if ($exists->fetchColumn()) {
            $pdo->prepare(
                "UPDATE customer_profiles
                 SET birth_date = ?, marketing_opt_in = ?, preferred_store_id = ?,
                     preferred_contact = ?, appointment_reminders = ?, notes = ?
                 WHERE user_id = ?"
            )->execute([$birthDate, $marketingOptIn, $preferredStoreId, $preferredContact, $reminders, $notes, $userId]);
        } else {
            $pdo->prepare(
                "INSERT INTO customer_profiles
                    (user_id, birth_date, marketing_opt_in, preferred_store_id, preferred_contact, appointment_reminders, notes)
                 VALUES (?, ?, ?, ?, ?, ?, ?)"
            )->execute([$userId, $birthDate, $marketingOptIn, $preferredStoreId, $preferredContact, $reminders, $notes]);
        }

        respond(['success' => true, 'message' => 'Preferences saved.'] + loadAccountSnapshot($pdo, $userId));
    }

    if ($action === 'save_address') {
        $addressId = !empty($input['id']) ? cleanUuidOrThrow($input['id'], 'Invalid address.') : null;
        $label = cleanText($input['label'] ?? '', 'Label', 1, 50, false) ?? 'Principal';
        $validated = validateAddress($input);
        $makeDefault = !empty($input['is_default']);

        $pdo->beginTransaction();

        if ($addressId) {
            $own = $pdo->prepare("SELECT is_default FROM addresses WHERE id = ? AND user_id = ?");
            $own->execute([$addressId, $userId]);
            $current = $own->fetch();
            if (!$current) {
                throw new CartException('Address not found.', 404);
            }

            if ($makeDefault) {
                $pdo->prepare("UPDATE addresses SET is_default = 0 WHERE user_id = ?")->execute([$userId]);
            }

            $pdo->prepare(
                "UPDATE addresses
                 SET label = ?, recipient_name = ?, phone = ?, street = ?, street_extra = ?,
                     city = ?, region = ?, postal_code = ?, country_code = ?, is_default = ?
                 WHERE id = ? AND user_id = ?"
            )->execute([
                $label, $validated['recipient_name'], $validated['phone'],
                $validated['street'], $validated['street_extra'], $validated['city'],
                $validated['region'], $validated['postal_code'], $validated['country_code'],
                ($makeDefault || (bool)$current['is_default']) ? 1 : 0,
                $addressId, $userId
            ]);
            $msg = 'Address updated.';
        } else {
            $countQuery = $pdo->prepare("SELECT COUNT(*) FROM addresses WHERE user_id = ?");
            $countQuery->execute([$userId]);
            $isFirst = (int)$countQuery->fetchColumn() === 0;

            if ($makeDefault || $isFirst) {
                $pdo->prepare("UPDATE addresses SET is_default = 0 WHERE user_id = ?")->execute([$userId]);
                $makeDefault = true;
            }

            $newId = newUuid();
            $pdo->prepare(
                "INSERT INTO addresses
                    (id, user_id, label, recipient_name, phone, street, street_extra,
                     city, region, postal_code, country_code, is_default)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            )->execute([
                $newId, $userId, $label, $validated['recipient_name'], $validated['phone'],
                $validated['street'], $validated['street_extra'], $validated['city'],
                $validated['region'], $validated['postal_code'], $validated['country_code'],
                $makeDefault ? 1 : 0
            ]);
            $msg = 'Address added.';
        }

        $pdo->commit();

        respond(['success' => true, 'message' => $msg] + loadAccountSnapshot($pdo, $userId));
    }

    if ($action === 'set_default_address') {
        $addressId = cleanUuidOrThrow($input['id'] ?? null, 'Invalid address.');

        $pdo->beginTransaction();

        $own = $pdo->prepare("SELECT id FROM addresses WHERE id = ? AND user_id = ?");
        $own->execute([$addressId, $userId]);
        if (!$own->fetchColumn()) {
            throw new CartException('Address not found.', 404);
        }

        $pdo->prepare("UPDATE addresses SET is_default = 0 WHERE user_id = ?")->execute([$userId]);
        $pdo->prepare("UPDATE addresses SET is_default = 1 WHERE id = ? AND user_id = ?")->execute([$addressId, $userId]);

        $pdo->commit();

        respond(['success' => true, 'message' => 'Default address updated.'] + loadAccountSnapshot($pdo, $userId));
    }

    if ($action === 'delete_address') {
        $addressId = cleanUuidOrThrow($input['id'] ?? null, 'Invalid address.');

        $pdo->beginTransaction();

        $own = $pdo->prepare("SELECT is_default FROM addresses WHERE id = ? AND user_id = ?");
        $own->execute([$addressId, $userId]);
        $row = $own->fetch();
        if (!$row) {
            throw new CartException('Address not found.', 404);
        }

        $pdo->prepare("DELETE FROM addresses WHERE id = ? AND user_id = ?")->execute([$addressId, $userId]);

        if ((int)$row['is_default'] === 1) {
            $nextQuery = $pdo->prepare("SELECT id FROM addresses WHERE user_id = ? ORDER BY created_at DESC LIMIT 1");
            $nextQuery->execute([$userId]);
            $nextId = $nextQuery->fetchColumn();
            if ($nextId) {
                $pdo->prepare("UPDATE addresses SET is_default = 1 WHERE id = ?")->execute([$nextId]);
            }
        }

        $pdo->commit();

        respond(['success' => true, 'message' => 'Address deleted.'] + loadAccountSnapshot($pdo, $userId));
    }

    respond(['success' => false, 'message' => 'Invalid action.'], 400);
} catch (CartException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    respond(['success' => false, 'message' => $e->getMessage()], $e->status);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log($e->getMessage());
    respond(['success' => false, 'message' => 'Unable to process your account request. Please try again.'], 500);
}
