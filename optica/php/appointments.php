<?php
require_once __DIR__.'/panel.php';

/*
|--------------------------------------------------------------------------
| Appointments API (visitor + logged-in buyer booking, confirmation, history)
|--------------------------------------------------------------------------
| GET  php/appointments.php?action=init
| GET  php/appointments.php?action=slots&store_id=1&date=2026-12-20&service=eye_exam
| GET  php/appointments.php?action=list   (logged-in buyer: upcoming + history)
| POST php/appointments.php (JSON body)
|        -> {action: 'book', service, store_id, date, time, contact_name, contact_email, contact_phone, reason}
|        -> {action: 'cancel', id}        (logged-in buyer)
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

function validateBookingDate(string $dateStr): DateTimeImmutable
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateStr)) {
        throw new CartException('Please choose a valid date (YYYY-MM-DD).');
    }

    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $dateStr);
    if (!$date || $date->format('Y-m-d') !== $dateStr) {
        throw new CartException('Please choose a valid date.');
    }

    $today = new DateTimeImmutable('today');
    $maxDate = $today->modify('+' . APPOINTMENT_MAX_DAYS_AHEAD . ' days');

    if ($date < $today) {
        throw new CartException('Please choose today or a future date.');
    }

    if ($date > $maxDate) {
        throw new CartException('Please choose a date within the next ' . APPOINTMENT_MAX_DAYS_AHEAD . ' days.');
    }

    return $date;
}

function buildStoreSlots(PDO $pdo, int $storeId, string $dateStr, int $durationMinutes): array
{
    $dayStart = "$dateStr 00:00:00";
    $dayEnd = "$dateStr 23:59:59";

    $bookedQuery = $pdo->prepare(
        "SELECT starts_at, ends_at
         FROM appointments
         WHERE store_id = ?
           AND status IN ('requested', 'confirmed', 'completed')
           AND starts_at < ?
           AND ends_at > ?"
    );
    $bookedQuery->execute([$storeId, $dayEnd, $dayStart]);
    $booked = $bookedQuery->fetchAll();

    $slots = [];
    $nowCutoff = new DateTimeImmutable('+30 minutes');

    $cursor = new DateTimeImmutable(sprintf('%s %02d:00:00', $dateStr, APPOINTMENT_OPEN_HOUR));
    $close = new DateTimeImmutable(sprintf('%s %02d:00:00', $dateStr, APPOINTMENT_CLOSE_HOUR));

    while ($cursor->modify("+{$durationMinutes} minutes") <= $close) {
        $slotEnd = $cursor->modify("+{$durationMinutes} minutes");
        $available = $cursor >= $nowCutoff;

        if ($available) {
            $sStr = $cursor->format('Y-m-d H:i:s');
            $eStr = $slotEnd->format('Y-m-d H:i:s');
            foreach ($booked as $b) {
                if (substr($b['starts_at'], 0, 19) < $eStr && substr($b['ends_at'], 0, 19) > $sStr) {
                    $available = false;
                    break;
                }
            }
        }

        $slots[] = [
            'time' => $cursor->format('H:i'),
            'end_time' => $slotEnd->format('H:i'),
            'available' => $available
        ];

        $cursor = $cursor->modify('+' . APPOINTMENT_SLOT_MINUTES . ' minutes');
    }

    return $slots;
}

function loadCustomerAppointments(PDO $pdo, string $userId): array
{
    $query = $pdo->prepare(
        "SELECT a.id, a.booking_reference, a.appointment_type, a.status,
                DATE_FORMAT(a.starts_at, '%Y-%m-%d %H:%i') AS starts_label,
                DATE_FORMAT(a.ends_at, '%H:%i') AS ends_time,
                a.starts_at, a.reason,
                s.name AS store_name, s.street AS store_street, s.city AS store_city,
                ex.id AS eye_exam_id, ex.prescription_id
         FROM appointments a
         JOIN stores s ON s.id = a.store_id
         LEFT JOIN eye_exams ex ON ex.appointment_id = a.id
         WHERE a.customer_id = ?
         ORDER BY a.starts_at DESC"
    );
    $query->execute([$userId]);

    $now = new DateTimeImmutable();
    $upcoming = [];
    $history = [];

    foreach ($query->fetchAll() as $row) {
        $startsDt = new DateTimeImmutable(substr($row['starts_at'], 0, 19));
        $service = APPOINTMENT_SERVICES[$row['appointment_type']] ?? null;

        $item = [
            'id' => $row['id'],
            'booking_reference' => $row['booking_reference'],
            'service' => $row['appointment_type'],
            'service_name' => $service ? $service['name'] : $row['appointment_type'],
            'status' => $row['status'],
            'starts_at' => $row['starts_label'],
            'ends_time' => $row['ends_time'],
            'reason' => $row['reason'],
            'store' => [
                'name' => $row['store_name'],
                'street' => $row['store_street'],
                'city' => $row['store_city']
            ],
            'has_prescription' => $row['prescription_id'] !== null,
            'can_cancel' => $startsDt > $now && in_array($row['status'], ['requested', 'confirmed'], true)
        ];

        if ($startsDt >= $now && in_array($row['status'], ['requested', 'confirmed'], true)) {
            $upcoming[] = $item;
        } else {
            $history[] = $item;
        }
    }

    // Upcoming: soonest first
    usort($upcoming, static fn (array $a, array $b): int => strcmp($a['starts_at'], $b['starts_at']));

    return ['upcoming' => $upcoming, 'history' => $history];
}

try {
    $method = $_SERVER['REQUEST_METHOD'];
    $userId = sessionUserId($pdo);

    if ($method === 'GET') {
        $action = $_GET['action'] ?? 'init';

        if ($action === 'init') {
            $services = [];
            foreach (APPOINTMENT_SERVICES as $code => $info) {
                $services[] = ['id' => $code] + $info;
            }

            $stores = $pdo->query(
                "SELECT id, name, phone, street, city, postal_code FROM stores WHERE active = 1 ORDER BY name"
            )->fetchAll();

            $user = null;
            if ($userId) {
                $uQuery = $pdo->prepare(
                    "SELECT u.first_name, u.last_name, u.email, u.phone, cp.preferred_store_id
                     FROM users u
                     LEFT JOIN customer_profiles cp ON cp.user_id = u.id
                     WHERE u.id = ?"
                );
                $uQuery->execute([$userId]);
                $u = $uQuery->fetch();
                if ($u) {
                    $user = [
                        'name' => trim($u['first_name'] . ' ' . $u['last_name']),
                        'email' => $u['email'],
                        'phone' => $u['phone'] ?: '',
                        'preferred_store_id' => $u['preferred_store_id'] !== null ? (int)$u['preferred_store_id'] : null
                    ];
                }
            }

            $today = new DateTimeImmutable('today');
            respond([
                'success' => true,
                'logged_in' => $user !== null,
                'user' => $user,
                'services' => $services,
                'stores' => $stores,
                'min_date' => $today->format('Y-m-d'),
                'max_date' => $today->modify('+' . APPOINTMENT_MAX_DAYS_AHEAD . ' days')->format('Y-m-d')
            ]);
        }

        if ($action === 'slots') {
            $storeId = filter_var($_GET['store_id'] ?? null, FILTER_VALIDATE_INT);
            $dateStr = trim((string)($_GET['date'] ?? ''));
            $service = (string)($_GET['service'] ?? 'eye_exam');

            if (!isset(APPOINTMENT_SERVICES[$service])) {
                throw new CartException('Please choose a valid service.');
            }

            $storeCheck = $storeId ? $pdo->prepare("SELECT id FROM stores WHERE id = ? AND active = 1") : null;
            if ($storeCheck) {
                $storeCheck->execute([$storeId]);
            }
            if (!$storeCheck || !$storeCheck->fetchColumn()) {
                throw new CartException('Please choose an active store.');
            }

            validateBookingDate($dateStr);
            $duration = (int)APPOINTMENT_SERVICES[$service]['duration_minutes'];

            respond([
                'success' => true,
                'date' => $dateStr,
                'store_id' => (int)$storeId,
                'slots' => buildStoreSlots($pdo, (int)$storeId, $dateStr, $duration)
            ]);
        }

        if ($action === 'list') {
            if (!$userId) {
                respond(['success' => false, 'message' => 'Please log in to see your appointments.'], 401);
            }

            respond(['success' => true] + loadCustomerAppointments($pdo, $userId));
        }

        respond(['success' => false, 'message' => 'Invalid action.'], 400);
    }

    if ($method !== 'POST') {
        respond(['success' => false, 'message' => 'Method not allowed.'], 405);
    }

    if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) {
        respond(['success' => false, 'message' => 'Unsupported content type.'], 415);
    }

    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        throw new CartException('Invalid request.', 400);
    }

    $action = $input['action'] ?? '';

    if ($action === 'book') {
        $panel = array_key_exists('panel_token', $input);
        if ($panel) requirePanelAction($pdo, 'appointments', $input);
        $move = $panel ? ($input['move'] ?? null) : null;
        $service = (string)($input['service'] ?? '');
        if (!isset(APPOINTMENT_SERVICES[$service])) {
            throw new CartException('Please choose a service.');
        }

        $storeId = filter_var($input['store_id'] ?? null, FILTER_VALIDATE_INT);
        $storeQuery = $storeId ? $pdo->prepare("SELECT id, name, street, city, phone FROM stores WHERE id = ? AND active = 1") : null;
        if ($storeQuery) {
            $storeQuery->execute([$storeId]);
        }
        $store = $storeQuery ? $storeQuery->fetch() : null;
        if (!$store) {
            throw new CartException('Please choose a store.');
        }

        $dateStr = trim((string)($input['date'] ?? ''));
        validateBookingDate($dateStr);

        $timeStr = trim((string)($input['time'] ?? ''));
        if (!preg_match('/^\d{2}:\d{2}$/', $timeStr)) {
            throw new CartException('Please choose an available time slot.');
        }

        $duration = (int)APPOINTMENT_SERVICES[$service]['duration_minutes'];
        $startDt = DateTimeImmutable::createFromFormat('Y-m-d H:i', "$dateStr $timeStr");
        if (!$startDt || $startDt->format('Y-m-d H:i') !== "$dateStr $timeStr") {
            throw new CartException('Invalid time selection.');
        }

        $openDt = new DateTimeImmutable(sprintf('%s %02d:00:00', $dateStr, APPOINTMENT_OPEN_HOUR));
        $closeDt = new DateTimeImmutable(sprintf('%s %02d:00:00', $dateStr, APPOINTMENT_CLOSE_HOUR));
        $endDt = $startDt->modify("+{$duration} minutes");

        if ((int)$startDt->format('i') % APPOINTMENT_SLOT_MINUTES !== 0 || $startDt < $openDt || $endDt > $closeDt || $startDt < new DateTimeImmutable('+30 minutes')) {
            throw new CartException('That time slot is no longer available. Please pick another time.');
        }

        $contactName = cleanText($input['contact_name'] ?? '', 'Full name', 2, 120);
        $contactEmail = strtolower((string)cleanText($input['contact_email'] ?? '', 'Email address', 5, 254));
        if (!filter_var($contactEmail, FILTER_VALIDATE_EMAIL)) {
            throw new CartException('Please enter a valid email address.');
        }
        $contactPhone = cleanText($input['contact_phone'] ?? '', 'Phone number', 6, 30, false);
        if ($contactPhone !== null && !preg_match('/^[0-9 +().-]{6,30}$/', $contactPhone)) {
            throw new CartException('Please enter a valid phone number.');
        }
        $reason = cleanText($input['reason'] ?? '', 'Notes / reason', 1, 500, false);

        $startSql = $startDt->format('Y-m-d H:i:s');
        $endSql = $endDt->format('Y-m-d H:i:s');

        $pdo->beginTransaction();

        $previous = null;
        if ($move) {
            $lookup = $pdo->prepare("SELECT * FROM appointments WHERE id=? FOR UPDATE");
            $lookup->execute([$move]);
            $previous = $lookup->fetch();
            if (!$previous || !in_array($previous['status'], ['requested','confirmed'], true)
                || $previous['starts_at'] !== ($input['original_start'] ?? null)
                || $previous['appointment_type'] !== $service || (int)$previous['store_id'] !== $storeId) {
                throw new CartException('Visit changed or closed. Reopen the calendar.', 409);
            }
        }
        $conflict = $pdo->prepare(
            "SELECT id FROM appointments
             WHERE store_id = ?
               AND status IN ('requested', 'confirmed', 'completed')
               AND starts_at < ?
               AND ends_at > ?
             FOR UPDATE"
        );
        $conflict->execute([(int)$storeId, $endSql, $startSql]);
        if ($conflict->fetchColumn()) {
            throw new CartException('Sorry, that time slot was just booked. Please select another available time.', 409);
        }

        if ($previous) {
            $appointmentId = $previous['id'];
            $bookingRef = $previous['booking_reference'];
            $pdo->prepare("UPDATE appointments SET starts_at=?, ends_at=? WHERE id=?")
                ->execute([$startSql, $endSql, $appointmentId]);
            $contactName = $previous['contact_name'];
            $contactEmail = $previous['contact_email'];
            $contactPhone = $previous['contact_phone'];
            $reason = $previous['reason'];
        } else {
            if ($panel) {
                // Unregistered visitors stay guests, never attach the employee's account.
                $userId = customerByEmail($pdo, $contactEmail);
            }
            $appointmentId = newUuid();
            $bookingRef = 'APT-' . strtoupper(bin2hex(random_bytes(3)));

            $pdo->prepare(
                "INSERT INTO appointments
                    (id, booking_reference, customer_id, contact_name, contact_email, contact_phone,
                     store_id, appointment_type, status, starts_at, ends_at, reason)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'requested', ?, ?, ?)"
            )->execute([
                $appointmentId,
                $bookingRef,
                $userId,
                $contactName,
                $contactEmail,
                $contactPhone,
                (int)$storeId,
                $service,
                $startSql,
                $endSql,
                $reason
            ]);

        }
        $pdo->commit();

        respond([
            'success' => true,
            'appointment' => [
                'id' => $appointmentId,
                'booking_reference' => $bookingRef,
                'service' => $service,
                'service_name' => APPOINTMENT_SERVICES[$service]['name'],
                'status' => $previous['status'] ?? 'requested',
                'date' => $dateStr,
                'time' => $timeStr,
                'end_time' => $endDt->format('H:i'),
                'contact_name' => $contactName,
                'contact_email' => $contactEmail,
                'contact_phone' => $contactPhone,
                'reason' => $reason,
                'store' => [
                    'name' => $store['name'],
                    'street' => $store['street'],
                    'city' => $store['city'],
                    'phone' => $store['phone']
                ]
            ]
        ], 201);
    }

    if ($action === 'cancel') {
        if (!$userId) {
            throw new CartException('Please log in to cancel an appointment.', 401);
        }

        $appointmentId = (string)($input['id'] ?? '');
        if (!preg_match('/^[0-9a-f-]{36}$/', $appointmentId)) {
            throw new CartException('Invalid appointment.');
        }

        $query = $pdo->prepare(
            "SELECT status, starts_at FROM appointments WHERE id = ? AND customer_id = ?"
        );
        $query->execute([$appointmentId, $userId]);
        $row = $query->fetch();

        if (!$row) {
            throw new CartException('Appointment not found.', 404);
        }

        if (!in_array($row['status'], ['requested', 'confirmed'], true)) {
            throw new CartException('This appointment can no longer be cancelled.', 409);
        }

        if (new DateTimeImmutable(substr($row['starts_at'], 0, 19)) <= new DateTimeImmutable()) {
            throw new CartException('Past appointments cannot be cancelled.', 409);
        }

        $pdo->prepare("UPDATE appointments SET status = 'cancelled' WHERE id = ? AND customer_id = ?")
            ->execute([$appointmentId, $userId]);

        respond(['success' => true, 'message' => 'Appointment cancelled.'] + loadCustomerAppointments($pdo, $userId));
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
    respond(['success' => false, 'message' => 'Unable to process appointments right now.'], 500);
}
