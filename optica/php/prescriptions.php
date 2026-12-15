<?php
require_once __DIR__.'/panel.php';

/*
|--------------------------------------------------------------------------
| Prescriptions API (logged-in customers only)
|--------------------------------------------------------------------------
| GET  php/prescriptions.php
|        -> list customer's prescriptions with OD/OI eye details
| POST php/prescriptions.php (JSON body)
|        -> {action: 'save', ...}
|        -> {action: 'delete', id}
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

function requireCustomerId(PDO $pdo): string
{
    $userId = sessionUserId($pdo);
    if (!$userId) {
        throw new CartException('Please log in to manage your prescriptions.', 401);
    }
    return $userId;
}

function cleanDecimal($value, string $label, float $min, float $max): ?float
{
    if ($value === null || $value === '') {
        return null;
    }

    if (!is_numeric($value)) {
        throw new CartException("$label must be a number.");
    }

    $num = round((float)$value, 2);
    if ($num < $min || $num > $max) {
        throw new CartException("$label must be between $min and $max.");
    }

    return $num;
}

function cleanAxis($value, string $eye): ?int
{
    if ($value === null || $value === '') {
        return null;
    }

    if (is_string($value) && ctype_digit($value)) {
        $value = (int)$value;
    }

    if (!is_int($value) || $value < 0 || $value > 180) {
        throw new CartException("$eye axis must be a whole number between 0 and 180.");
    }

    return $value;
}

function cleanEyeData($raw, string $eye): array
{
    if (!is_array($raw)) {
        $raw = [];
    }

    $sphere = cleanDecimal($raw['sphere'] ?? null, "$eye sphere", -20.0, 20.0);
    $cylinder = cleanDecimal($raw['cylinder'] ?? null, "$eye cylinder", -10.0, 10.0);
    $axis = cleanAxis($raw['axis'] ?? null, $eye);
    $addition = cleanDecimal($raw['addition'] ?? null, "$eye addition", 0.0, 5.0);
    $prism = cleanDecimal($raw['prism'] ?? null, "$eye prism", 0.0, 15.0);
    $base = cleanText($raw['base_direction'] ?? '', "$eye base direction", 1, 20, false);

    if ($cylinder !== null && $cylinder != 0.0 && $axis === null) {
        throw new CartException("Please enter an axis (0-180) when $eye cylinder is set.");
    }

    return [
        'sphere' => $sphere,
        'cylinder' => $cylinder,
        'axis' => $axis,
        'addition' => $addition,
        'prism' => $prism,
        'base_direction' => $base
    ];
}

function formatEyeSummary(?array $eye): string
{
    if (!$eye) {
        return '—';
    }

    $parts = [];
    if ($eye['sphere'] !== null) {
        $parts[] = sprintf('%+.2f', $eye['sphere']);
    }
    if ($eye['cylinder'] !== null) {
        $cyl = sprintf('%+.2f', $eye['cylinder']);
        $parts[] = $eye['axis'] !== null ? "$cyl x {$eye['axis']}°" : $cyl;
    }
    if ($eye['addition'] !== null) {
        $parts[] = 'ADD ' . sprintf('%+.2f', $eye['addition']);
    }

    return $parts ? implode(' ', $parts) : '—';
}

function loadCustomerPrescriptions(PDO $pdo, string $userId): array
{
    $query = $pdo->prepare(
        "SELECT id, customer_id, created_by, issued_at, expires_at, prescriber_name,
                clinic_name, pd_distance_mm, notes,
                (expires_at IS NOT NULL AND expires_at < CURDATE()) AS is_expired
         FROM prescriptions
         WHERE customer_id = ?
         ORDER BY issued_at DESC, created_at DESC"
    );
    $query->execute([$userId]);
    $rows = $query->fetchAll();

    if (!$rows) {
        return [];
    }

    $ids = array_column($rows, 'id');
    $marks = implode(',', array_fill(0, count($ids), '?'));
    $eyeQuery = $pdo->prepare(
        "SELECT prescription_id, eye, sphere, cylinder, axis, addition, prism, base_direction
         FROM prescription_eyes
         WHERE prescription_id IN ($marks)"
    );
    $eyeQuery->execute($ids);

    $eyesByRx = [];
    foreach ($eyeQuery->fetchAll() as $e) {
        $eyesByRx[$e['prescription_id']][$e['eye']] = [
            'sphere' => $e['sphere'] !== null ? (float)$e['sphere'] : null,
            'cylinder' => $e['cylinder'] !== null ? (float)$e['cylinder'] : null,
            'axis' => $e['axis'] !== null ? (int)$e['axis'] : null,
            'addition' => $e['addition'] !== null ? (float)$e['addition'] : null,
            'prism' => $e['prism'] !== null ? (float)$e['prism'] : null,
            'base_direction' => $e['base_direction']
        ];
    }

    return array_map(static function (array $r) use ($eyesByRx): array {
        $od = $eyesByRx[$r['id']]['OD'] ?? null;
        $oi = $eyesByRx[$r['id']]['OI'] ?? null;
        $summary = 'OD ' . formatEyeSummary($od) . ' / OI ' . formatEyeSummary($oi);
        $source = $r['prescriber_name'] ?: ($r['clinic_name'] ?: 'Self-entered');

        return [
            'id' => $r['id'],
            'issued_at' => $r['issued_at'],
            'expires_at' => $r['expires_at'],
            'is_expired' => (bool)$r['is_expired'],
            'is_clinical' => $r['created_by'] !== null && $r['created_by'] !== $r['customer_id'],
            'prescriber_name' => $r['prescriber_name'],
            'clinic_name' => $r['clinic_name'],
            'pd_distance_mm' => $r['pd_distance_mm'] !== null ? (float)$r['pd_distance_mm'] : null,
            'notes' => $r['notes'],
            'eyes' => [
                'OD' => $od,
                'OI' => $oi
            ],
            'summary' => $summary,
            'label' => "{$r['issued_at']} · $source ($summary)"
        ];
    }, $rows);
}

try {
    $method = $_SERVER['REQUEST_METHOD'];

    if ($method === 'GET') {
        $userId = requireCustomerId($pdo);
        respond(['success' => true, 'prescriptions' => loadCustomerPrescriptions($pdo, $userId)]);
    }

    if ($method !== 'POST') {
        respond(['success' => false, 'message' => 'Method not allowed.'], 405);
    }

    if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) {
        respond(['success' => false, 'message' => 'Unsupported content type.'], 415);
    }

    $userId = requireCustomerId($pdo);
    $input = json_decode(file_get_contents('php://input'), true);

    if (!is_array($input)) {
        throw new CartException('Invalid request.', 400);
    }

    $action = $input['action'] ?? '';
    $actor = $userId;
    $clinical = array_key_exists('patient_email', $input);
    if ($clinical) {
        requirePanelAction($pdo, 'prescriptions', $input);
        $userId = customerByEmail($pdo, (string)$input['patient_email']);
        if (!$userId) throw new CartException('No active customer with this email.', 404);
        if ($action === 'lookup') {
            respond(['success'=>true, 'patient_id'=>$userId,
                'prescriptions'=>loadCustomerPrescriptions($pdo,$userId)]);
        }
        if (($input['patient_id'] ?? null) !== $userId || $action !== 'save') {
            throw new CartException('Reopen the customer before saving.', 403);
        }
    }

    if ($action === 'save') {
        $rxId = !empty($input['id']) ? (string)$input['id'] : null;
        if ($rxId !== null && !preg_match('/^[0-9a-f-]{36}$/', $rxId)) {
            throw new CartException('Invalid prescription.');
        }

        $issuedAt = trim((string)($input['issued_at'] ?? ''));
        $expiresAt = trim((string)($input['expires_at'] ?? ''));

        $issuedDt = DateTimeImmutable::createFromFormat('!Y-m-d', $issuedAt);
        if (!$issuedDt || $issuedDt->format('Y-m-d') !== $issuedAt) {
            throw new CartException('Please enter a valid issue date (YYYY-MM-DD).');
        }
        if ($issuedDt > new DateTimeImmutable('today')) {
            throw new CartException('Issue date cannot be in the future.');
        }

        $expiresVal = null;
        if ($expiresAt !== '') {
            $expiresDt = DateTimeImmutable::createFromFormat('!Y-m-d', $expiresAt);
            if (!$expiresDt || $expiresDt->format('Y-m-d') !== $expiresAt) {
                throw new CartException('Please enter a valid expiry date (YYYY-MM-DD).');
            }
            if ($expiresDt < $issuedDt) {
                throw new CartException('Expiry date must be on or after the issue date.');
            }
            $expiresVal = $expiresAt;
        }

        $pd = cleanDecimal($input['pd_distance_mm'] ?? null, 'Pupillary distance (PD)', 40.0, 80.0);
        $prescriber = cleanText($input['prescriber_name'] ?? '', 'Prescriber name', 2, 160, false);
        $clinic = cleanText($input['clinic_name'] ?? '', 'Clinic name', 2, 160, false);
        $notes = cleanText($input['notes'] ?? '', 'Notes', 1, 500, false);

        $eyesInput = $input['eyes'] ?? [];
        $od = cleanEyeData($eyesInput['OD'] ?? [], 'OD');
        $oi = cleanEyeData($eyesInput['OI'] ?? [], 'OI');

        $hasValues = false;
        foreach ([$od, $oi] as $eyeData) {
            foreach ($eyeData as $v) {
                if ($v !== null) {
                    $hasValues = true;
                    break 2;
                }
            }
        }
        if (!$hasValues) {
            throw new CartException('Please enter optical values for at least one eye (OD or OI).');
        }

        $pdo->beginTransaction();

        if ($rxId) {
            $own = $pdo->prepare("SELECT id FROM prescriptions WHERE id = ? AND customer_id = ? AND (created_by IS NULL OR created_by=customer_id OR created_by=?) FOR UPDATE");
            $own->execute([$rxId, $userId, $actor]);
            if (!$own->fetchColumn()) {
                throw new CartException('Prescription not found.', 404);
            }

            $used = $pdo->prepare("SELECT 1 FROM order_items WHERE prescription_id = ? LIMIT 1 FOR UPDATE");
            $used->execute([$rxId]);
            if ($used->fetchColumn()) {
                throw new CartException('This prescription is linked to an order. Add a new prescription instead.', 409);
            }

            $pdo->prepare(
                "UPDATE prescriptions
                 SET created_by = ?, issued_at = ?, expires_at = ?, prescriber_name = ?, clinic_name = ?,
                     pd_distance_mm = ?, notes = ?
                 WHERE id = ? AND customer_id = ?"
            )->execute([$actor, $issuedAt, $expiresVal, $prescriber, $clinic, $pd, $notes, $rxId, $userId]);

            $pdo->prepare("DELETE FROM prescription_eyes WHERE prescription_id = ?")->execute([$rxId]);
            $message = 'Prescription updated.';
        } else {
            $rxId = newUuid();
            $pdo->prepare(
                "INSERT INTO prescriptions
                    (id, customer_id, created_by, issued_at, expires_at, prescriber_name, clinic_name, pd_distance_mm, notes)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
            )->execute([$rxId, $userId, $actor, $issuedAt, $expiresVal, $prescriber, $clinic, $pd, $notes]);
            $message = 'Prescription saved.';
        }

        $insertEye = $pdo->prepare(
            "INSERT INTO prescription_eyes
                (prescription_id, eye, sphere, cylinder, axis, addition, prism, base_direction)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
        );

        foreach (['OD' => $od, 'OI' => $oi] as $eyeCode => $eyeData) {
            $insertEye->execute([
                $rxId,
                $eyeCode,
                $eyeData['sphere'],
                $eyeData['cylinder'],
                $eyeData['axis'],
                $eyeData['addition'],
                $eyeData['prism'],
                $eyeData['base_direction']
            ]);
        }

        $pdo->commit();

        respond([
            'success' => true,
            'message' => $message,
            'prescription_id' => $rxId,
            'prescriptions' => loadCustomerPrescriptions($pdo, $userId)
        ]);
    }

    if ($action === 'delete') {
        $rxId = (string)($input['id'] ?? '');
        if (!preg_match('/^[0-9a-f-]{36}$/', $rxId)) {
            throw new CartException('Invalid prescription.');
        }

        $pdo->beginTransaction();
        $own = $pdo->prepare("SELECT id FROM prescriptions WHERE id = ? AND customer_id = ? AND (created_by IS NULL OR created_by=customer_id) FOR UPDATE");
        $own->execute([$rxId, $userId]);
        if (!$own->fetchColumn()) {
            throw new CartException('Prescription not found.', 404);
        }

        $usedInOrder = $pdo->prepare("SELECT COUNT(*) FROM order_items WHERE prescription_id = ?");
        $usedInOrder->execute([$rxId]);
        if ((int)$usedInOrder->fetchColumn() > 0) {
            throw new CartException('This prescription is attached to an existing order and cannot be deleted.', 409);
        }

        $pdo->prepare("UPDATE cart_items SET prescription_id = NULL WHERE prescription_id = ?")->execute([$rxId]);
        $pdo->prepare("DELETE FROM prescription_eyes WHERE prescription_id = ?")->execute([$rxId]);
        $pdo->prepare("DELETE FROM prescriptions WHERE id = ? AND customer_id = ?")->execute([$rxId, $userId]);
        $pdo->commit();

        respond([
            'success' => true,
            'message' => 'Prescription deleted.',
            'prescriptions' => loadCustomerPrescriptions($pdo, $userId)
        ]);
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
    respond(['success' => false, 'message' => 'Unable to process prescriptions right now.'], 500);
}
