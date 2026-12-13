<?php

/*
|--------------------------------------------------------------------------
| Orders API (read-only, logged-in customers see only their own orders)
|--------------------------------------------------------------------------
| GET php/orders.php?action=list
| GET php/orders.php?action=get&number=1001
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

try {

    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        respond(['success' => false, 'message' => 'Method not allowed.'], 405);
    }

    $userId = sessionUserId($pdo);

    if (!$userId) {
        respond(['success' => false, 'message' => 'Please log in to see your orders.'], 401);
    }

    // Orders nobody paid in time are cancelled and their stock released
    releaseExpiredOrdersQuietly($pdo);

    $action = $_GET['action'] ?? 'list';

    /*
    |----------------------------------------------------------------------
    | LIST: newest first
    |----------------------------------------------------------------------
    */
    if ($action === 'list') {

        $query = $pdo->prepare(
            "SELECT o.order_number, o.status, o.grand_total, o.delivery_method,
                    DATE_FORMAT(o.placed_at, '%Y-%m-%d') AS placed_on,
                    (SELECT COALESCE(SUM(oi.quantity), 0) FROM order_items oi WHERE oi.order_id = o.id) AS item_count,
                    sh.status AS shipment_status, sh.tracking_number, sh.carrier
             FROM orders o
             LEFT JOIN shipments sh ON sh.order_id = o.id
             WHERE o.customer_id = ?
             ORDER BY o.placed_at DESC
             LIMIT 100"
        );
        $query->execute([$userId]);

        $orders = array_map(static function (array $o): array {
            return [
                'order_number' => (int)$o['order_number'],
                'status' => $o['status'],
                'grand_total' => (float)$o['grand_total'],
                'delivery_method' => SHIPPING_METHODS[$o['delivery_method']]['name'] ?? $o['delivery_method'],
                'placed_on' => $o['placed_on'],
                'item_count' => (int)$o['item_count'],
                'shipment_status' => $o['shipment_status'],
                'tracking_number' => $o['tracking_number'],
                'carrier' => $o['carrier']
            ];
        }, $query->fetchAll());

        respond(['success' => true, 'orders' => $orders]);
    }

    /*
    |----------------------------------------------------------------------
    | GET: one order with its lines, delivery, payment and history
    |----------------------------------------------------------------------
    */
    if ($action === 'get') {

        $number = $_GET['number'] ?? '';

        if (!is_string($number) || !ctype_digit($number) || strlen($number) > 18) {
            respond(['success' => false, 'message' => 'Invalid order number.'], 422);
        }

        // The customer_id condition is what keeps other people's orders private
        $query = $pdo->prepare(
            "SELECT o.*, c.code AS coupon_code,
                    DATE_FORMAT(o.placed_at, '%Y-%m-%d %H:%i') AS placed_label,
                    TIMESTAMPDIFF(SECOND, NOW(6),
                                  DATE_ADD(o.placed_at, INTERVAL " . (int)ORDER_PAYMENT_WINDOW_MINUTES . " MINUTE)) AS seconds_left,
                    st.name AS store_name, st.street AS store_street,
                    st.city AS store_city, st.postal_code AS store_postal_code
             FROM orders o
             LEFT JOIN coupons c ON c.id = o.coupon_id
             LEFT JOIN stores st ON st.id = o.pickup_store_id
             WHERE o.order_number = ? AND o.customer_id = ?"
        );
        $query->execute([(int)$number, $userId]);
        $order = $query->fetch();

        if (!$order) {
            respond(['success' => false, 'message' => 'Order not found.'], 404);
        }

        $itemsQuery = $pdo->prepare(
            "SELECT oi.product_name, oi.sku, oi.variant_description, oi.quantity,
                    oi.unit_price, oi.discount_total, oi.line_total, oi.prescription_id,
                    pr.issued_at AS rx_issued_at, pr.prescriber_name AS rx_prescriber,
                    od.sphere AS rx_od_sphere, oi_eye.sphere AS rx_oi_sphere,
                    COALESCE(
                        (SELECT im.image_url FROM product_images im
                          WHERE im.variant_id = oi.variant_id ORDER BY im.sort_order ASC LIMIT 1),
                        (SELECT im.image_url FROM product_images im
                           JOIN product_variants v ON v.product_id = im.product_id
                          WHERE v.id = oi.variant_id AND im.variant_id IS NULL
                          ORDER BY im.is_primary DESC, im.sort_order ASC LIMIT 1)
                    ) AS image
             FROM order_items oi
             LEFT JOIN prescriptions pr ON pr.id = oi.prescription_id
             LEFT JOIN prescription_eyes od ON od.prescription_id = pr.id AND od.eye = 'OD'
             LEFT JOIN prescription_eyes oi_eye ON oi_eye.prescription_id = pr.id AND oi_eye.eye = 'OI'
             WHERE oi.order_id = ?
             ORDER BY oi.product_name ASC, oi.sku ASC"
        );
        $itemsQuery->execute([$order['id']]);

        $historyQuery = $pdo->prepare(
            "SELECT new_status, note, DATE_FORMAT(changed_at, '%Y-%m-%d %H:%i') AS changed_label
             FROM order_status_history WHERE order_id = ? ORDER BY id ASC"
        );
        $historyQuery->execute([$order['id']]);

        $paymentQuery = $pdo->prepare(
            "SELECT status, method FROM payments WHERE order_id = ? ORDER BY created_at DESC LIMIT 1"
        );
        $paymentQuery->execute([$order['id']]);
        $payment = $paymentQuery->fetch() ?: null;

        $shipmentQuery = $pdo->prepare(
            "SELECT carrier, status, tracking_number,
                    DATE_FORMAT(shipped_at, '%Y-%m-%d %H:%i') AS shipped_at,
                    DATE_FORMAT(delivered_at, '%Y-%m-%d %H:%i') AS delivered_at
             FROM shipments WHERE order_id = ? LIMIT 1"
        );
        $shipmentQuery->execute([$order['id']]);

        $address = null;

        if ($order['shipping_address_id']) {
            $addressQuery = $pdo->prepare(
                "SELECT recipient_name, phone, street, street_extra, city, region, postal_code, country_code
                 FROM addresses WHERE id = ? AND user_id = ?"
            );
            $addressQuery->execute([$order['shipping_address_id'], $userId]);
            $address = $addressQuery->fetch() ?: null;
        }

        $isPending = $order['status'] === 'pending';

        respond([
            'success' => true,
            'order' => [
                'order_number' => (int)$order['order_number'],
                'status' => $order['status'],
                'placed_at' => $order['placed_label'],
                'customer_email' => $order['customer_email'],
                'note' => $order['customer_note'],
                'coupon_code' => $order['coupon_code'],
                'subtotal' => (float)$order['subtotal'],
                'discount_total' => (float)$order['discount_total'],
                'shipping_total' => (float)$order['shipping_total'],
                'tax_total' => (float)$order['tax_total'],
                'grand_total' => (float)$order['grand_total'],
                'awaiting_payment' => $isPending && (!$payment || !in_array($payment['status'], ['authorized', 'paid'], true)),
                'seconds_left' => $isPending ? max(0, (int)$order['seconds_left']) : null,
                'delivery' => [
                    'method' => $order['delivery_method'],
                    'name' => SHIPPING_METHODS[$order['delivery_method']]['name'] ?? $order['delivery_method'],
                    'is_pickup' => $order['pickup_store_id'] !== null,
                    'store' => $order['pickup_store_id'] !== null ? [
                        'name' => $order['store_name'],
                        'street' => $order['store_street'],
                        'city' => $order['store_city'],
                        'postal_code' => $order['store_postal_code']
                    ] : null,
                    'address' => $address,
                    'shipment' => $shipmentQuery->fetch() ?: null
                ],
                'payment' => $payment,
                'payment_options' => [
                    'methods' => PAYMENT_METHODS,
                    'demo_mode' => PAYMENT_DEMO_MODE
                ],
                'items' => array_map(static function (array $i): array {
                    $rxLabel = null;
                    if ($i['prescription_id'] && $i['rx_issued_at']) {
                        $od = $i['rx_od_sphere'] !== null ? sprintf('%+.2f', (float)$i['rx_od_sphere']) : '—';
                        $oi = $i['rx_oi_sphere'] !== null ? sprintf('%+.2f', (float)$i['rx_oi_sphere']) : '—';
                        $rxLabel = "{$i['rx_issued_at']} · " . ($i['rx_prescriber'] ?: 'Self-entered') . " (OD $od / OI $oi)";
                    }

                    return [
                        'product_name' => $i['product_name'],
                        'sku' => $i['sku'],
                        'variant' => $i['variant_description'],
                        'quantity' => (int)$i['quantity'],
                        'unit_price' => (float)$i['unit_price'],
                        'discount' => (float)$i['discount_total'],
                        'line_total' => (float)$i['line_total'],
                        'image' => $i['image'],
                        'prescription_label' => $rxLabel
                    ];
                }, $itemsQuery->fetchAll()),
                'history' => $historyQuery->fetchAll()
            ]
        ]);
    }

    respond(['success' => false, 'message' => 'Invalid action.'], 400);

} catch (Throwable $e) {

    error_log($e->getMessage());

    respond(['success' => false, 'message' => 'We could not load your orders. Please try again.'], 500);
}
