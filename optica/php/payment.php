<?php

/*
|--------------------------------------------------------------------------
| Payment API (logged-in customers only) - SIMULATED "demo" payment
|--------------------------------------------------------------------------
| POST php/payment.php (JSON body)
|        {order_number, method: card|paypal|bizum, simulate_decline: bool}
|        -> pays a pending order of the logged-in customer.
|
| No card data is asked for or stored: this is a demo provider. To connect a
| real provider later (Stripe, Redsys...), replace the block marked
| "PROVIDER" below; everything around it (checks, stock, order status) stays.
|
| On success: payment saved as "paid", order goes pending -> confirmed and
| the reserved stock becomes a real sale (see convertReservationToSale).
| On a declined payment: the order stays pending so the customer can try
| again until the payment window closes.
|--------------------------------------------------------------------------
*/

require_once __DIR__ . '/session.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/checkout_lib.php';
require_once __DIR__ . '/invoice_lib.php';

const PAYMENT_MAX_FAILED_ATTEMPTS = 5;   // declined payments allowed per order

function respond(array $data, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

try {

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        respond(['success' => false, 'message' => 'Method not allowed.'], 405);
    }

    // JSON bodies only: a form on another site cannot send this content type
    // without the browser's permission, which blocks forged requests.
    if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) {
        respond(['success' => false, 'message' => 'Unsupported content type.'], 415);
    }

    $userId = sessionUserId($pdo);

    if (!$userId) {
        throw new CartException('Please log in to pay for your order.', 401);
    }

    $input = json_decode(file_get_contents('php://input'), true);

    if (!is_array($input)) {
        throw new CartException('Invalid request.');
    }

    $number = $input['order_number'] ?? null;

    if (is_int($number)) {
        $number = (string)$number;
    }

    if (!is_string($number) || !ctype_digit($number) || strlen($number) > 18) {
        throw new CartException('Invalid order number.');
    }

    $methodCode = $input['method'] ?? '';

    if (!is_string($methodCode) || !isset(PAYMENT_METHODS[$methodCode])) {
        throw new CartException('Please choose a payment method.');
    }

    $decline = PAYMENT_DEMO_MODE && !empty($input['simulate_decline']);

    $pdo->beginTransaction();

    // Lock the order: two clicks (or two tabs) can never pay it twice.
    // customer_id keeps other people's orders out of reach.
    $query = $pdo->prepare(
        "SELECT id, order_number, status, grand_total,
                TIMESTAMPDIFF(SECOND, NOW(6),
                              DATE_ADD(placed_at, INTERVAL " . (int)ORDER_PAYMENT_WINDOW_MINUTES . " MINUTE)) AS seconds_left
         FROM orders
         WHERE order_number = ? AND customer_id = ?
         FOR UPDATE"
    );
    $query->execute([(int)$number, $userId]);
    $order = $query->fetch();

    if (!$order) {
        throw new CartException('We could not find that order.', 404);
    }

    if ($order['status'] !== 'pending') {
        throw new CartException(
            $order['status'] === 'cancelled'
                ? 'This order has been cancelled and cannot be paid.'
                : 'This order has already been paid.',
            409
        );
    }

    // Window closed: the order is cancelled (stock and coupon released) after this transaction
    if ((int)$order['seconds_left'] <= 0) {
        $pdo->rollBack();
        releaseExpiredOrdersQuietly($pdo);

        respond([
            'success' => false,
            'expired' => true,
            'message' => 'The time to pay has run out and the order was cancelled. Please place a new order.'
        ], 409);
    }

    $orderId = $order['id'];

    $counts = $pdo->prepare(
        "SELECT SUM(status IN ('authorized', 'paid')) AS done, SUM(status = 'failed') AS failed
         FROM payments WHERE order_id = ?"
    );
    $counts->execute([$orderId]);
    $counts = $counts->fetch();

    if ((int)$counts['done'] > 0) {
        throw new CartException('This order has already been paid.', 409);
    }

    if ((int)$counts['failed'] >= PAYMENT_MAX_FAILED_ATTEMPTS) {
        throw new CartException('Too many declined payments for this order. Please place a new order.', 429);
    }

    // ===== PROVIDER: the simulated payment decides here ======================
    $approved = !$decline;
    $reference = 'DEMO-' . strtoupper(substr(str_replace('-', '', newUuid()), 0, 16));
    // =========================================================================

    $insert = $pdo->prepare(
        "INSERT INTO payments (id, order_id, provider, provider_reference, method, status, amount, currency, paid_at)
         VALUES (?, ?, 'demo', ?, ?, ?, ?, 'EUR', " . ($approved ? 'CURRENT_TIMESTAMP(6)' : 'NULL') . ")"
    );
    $insert->execute([
        newUuid(), $orderId, $reference, $methodCode,
        $approved ? 'paid' : 'failed', $order['grand_total']
    ]);

    if (!$approved) {
        $pdo->commit();

        respond([
            'success' => false,
            'declined' => true,
            'message' => 'Your payment was declined. No money was taken. You can try again or use another method.'
        ], 402);
    }

    convertReservationToSale($pdo, $orderId, (int)$order['order_number']);

    // The history trigger records pending -> confirmed
    $pdo->prepare("UPDATE orders SET status = 'confirmed' WHERE id = ? AND status = 'pending'")
        ->execute([$orderId]);

    $pdo->commit();

    $invoiceEmail = ['sent' => false, 'transport' => null, 'outbox_file' => null];
    try {
        $invoiceEmail = emailOrderInvoice($pdo, $userId, (int)$order['order_number']);
    } catch (Throwable $mailErr) {
        error_log('Invoice email after payment failed: ' . $mailErr->getMessage());
    }

    respond([
        'success' => true,
        'order' => [
            'order_number' => (int)$order['order_number'],
            'status' => 'confirmed',
            'payment_reference' => $reference
        ],
        'invoice_email' => [
            'sent' => (bool)($invoiceEmail['sent'] ?? false),
            'transport' => $invoiceEmail['transport'] ?? null
        ]
    ]);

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

    respond(['success' => false, 'message' => 'We could not process your payment. Please try again.'], 500);
}
