<?php

/*
|--------------------------------------------------------------------------
| Checkout API (logged-in customers only)
|--------------------------------------------------------------------------
| GET  php/checkout.php?action=init
|        -> cart with totals, saved addresses, pickup stores, delivery methods
| POST php/checkout.php (JSON body)
|        {action: place_order, delivery_method, address_id | address,
|         pickup_store_id, note, expected_total}
|        -> creates the order (status "pending", stock reserved) and empties
|           the cart. Payment is a separate step.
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

/* The logged-in customer, or a 401 so the page can ask them to log in. */
function requireCustomer(PDO $pdo): array
{
    $userId = sessionUserId($pdo);

    if (!$userId) {
        throw new CartException('Please log in to check out.', 401);
    }

    $query = $pdo->prepare("SELECT id, email, first_name, last_name FROM users WHERE id = ?");
    $query->execute([$userId]);

    return $query->fetch();
}

function cleanUuid($value): string
{
    if (!is_string($value) || !preg_match('/^[0-9a-f-]{36}$/', $value)) {
        throw new CartException('Invalid selection.');
    }

    return $value;
}

try {

    $method = $_SERVER['REQUEST_METHOD'];

    /*
    |----------------------------------------------------------------------
    | INIT: everything the checkout page needs
    |----------------------------------------------------------------------
    */
    if ($method === 'GET') {

        if (($_GET['action'] ?? '') !== 'init') {
            respond(['success' => false, 'message' => 'Invalid action.'], 400);
        }

        $user = requireCustomer($pdo);

        cancelExpiredOrders($pdo);

        $cartId = findCartId($pdo, false);
        $cart = loadCartWithTotals($pdo, $cartId);

        $payableCents = toCents($cart['subtotal']) - toCents($cart['discount']);

        $methods = array_values(array_map(static function (array $m): array {
            $m['price'] = fromCents($m['price_cents']);
            unset($m['price_cents']);
            return $m;
        }, shippingOptions($payableCents)));

        // Saved addresses, default first
        $addressQuery = $pdo->prepare(
            "SELECT id, label, recipient_name, phone, street, street_extra, city,
                    region, postal_code, country_code, is_default
             FROM addresses WHERE user_id = ?
             ORDER BY is_default DESC, created_at DESC"
        );
        $addressQuery->execute([$user['id']]);

        // Pickup stores, and whether each one has every item in stock
        $stores = $pdo->query(
            "SELECT id, name, street, city, postal_code FROM stores WHERE active = 1 ORDER BY name"
        )->fetchAll();

        $stockByStore = [];

        if ($cart['items']) {
            $ids = array_column($cart['items'], 'variant_id');
            $marks = implode(',', array_fill(0, count($ids), '?'));

            $stockQuery = $pdo->prepare(
                "SELECT store_id, variant_id, GREATEST(quantity - reserved_quantity, 0) AS available
                 FROM inventory WHERE variant_id IN ($marks)"
            );
            $stockQuery->execute($ids);

            foreach ($stockQuery->fetchAll() as $row) {
                $stockByStore[$row['store_id']][$row['variant_id']] = (int)$row['available'];
            }
        }

        foreach ($stores as &$store) {
            $store['can_fulfil'] = (bool)$cart['items'];

            foreach ($cart['items'] as $item) {
                if (($stockByStore[$store['id']][$item['variant_id']] ?? 0) < $item['quantity']) {
                    $store['can_fulfil'] = false;
                }
            }
        }
        unset($store);

        $rxQuery = $pdo->prepare(
            "SELECT p.id, p.issued_at, p.expires_at, p.prescriber_name,
                    od.sphere AS od_sphere, oi_eye.sphere AS oi_sphere
             FROM prescriptions p
             LEFT JOIN prescription_eyes od ON od.prescription_id = p.id AND od.eye = 'OD'
             LEFT JOIN prescription_eyes oi_eye ON oi_eye.prescription_id = p.id AND oi_eye.eye = 'OI'
             WHERE p.customer_id = ?
               AND (p.expires_at IS NULL OR p.expires_at >= CURDATE())
             ORDER BY p.issued_at DESC, p.created_at DESC"
        );
        $rxQuery->execute([$user['id']]);
        $prescriptions = array_map(static function (array $r): array {
            $od = $r['od_sphere'] !== null ? sprintf('%+.2f', (float)$r['od_sphere']) : '—';
            $oi = $r['oi_sphere'] !== null ? sprintf('%+.2f', (float)$r['oi_sphere']) : '—';
            $source = $r['prescriber_name'] ?: 'Self-entered';
            return [
                'id' => $r['id'],
                'issued_at' => $r['issued_at'],
                'expires_at' => $r['expires_at'],
                'label' => "{$r['issued_at']} · $source (OD $od / OI $oi)"
            ];
        }, $rxQuery->fetchAll());

        respond([
            'success' => true,
            'user' => [
                'name' => trim($user['first_name'] . ' ' . $user['last_name']),
                'email' => $user['email']
            ],
            'cart' => $cart,
            'addresses' => $addressQuery->fetchAll(),
            'prescriptions' => $prescriptions,
            'stores' => $stores,
            'shipping_methods' => $methods,
            'countries' => SHIPPING_COUNTRIES,
            'payment_window_minutes' => ORDER_PAYMENT_WINDOW_MINUTES
        ]);
    }

    if ($method !== 'POST') {
        respond(['success' => false, 'message' => 'Method not allowed.'], 405);
    }

    // JSON bodies only (see cart.php: this blocks forged cross-site forms)
    if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) {
        respond(['success' => false, 'message' => 'Unsupported content type.'], 415);
    }

    $input = json_decode(file_get_contents('php://input'), true);

    if (!is_array($input) || ($input['action'] ?? '') !== 'place_order') {
        respond(['success' => false, 'message' => 'Invalid request.'], 400);
    }

    /*
    |----------------------------------------------------------------------
    | PLACE ORDER
    |----------------------------------------------------------------------
    */
    $user = requireCustomer($pdo);

    $methodId = $input['delivery_method'] ?? '';

    if (!is_string($methodId) || !isset(SHIPPING_METHODS[$methodId])) {
        throw new CartException('Please choose a delivery method.');
    }

    $needsAddress = SHIPPING_METHODS[$methodId]['needs_address'];

    // Check everything the customer typed before touching the database
    $newAddress = null;
    $addressId = null;
    $storeId = null;

    if ($needsAddress) {

        if (!empty($input['address_id'])) {

            $addressId = cleanUuid($input['address_id']);

            $own = $pdo->prepare("SELECT country_code FROM addresses WHERE id = ? AND user_id = ?");
            $own->execute([$addressId, $user['id']]);
            $country = $own->fetchColumn();

            if (!$country) {
                throw new CartException('Please choose a valid address.');
            }

            if (!isset(SHIPPING_COUNTRIES[$country])) {
                throw new CartException('We do not deliver to the country of that address.');
            }

        } else {
            $newAddress = validateAddress($input['address'] ?? null);
        }

    } else {

        $storeId = filter_var($input['pickup_store_id'] ?? null, FILTER_VALIDATE_INT);

        $store = $storeId ? $pdo->prepare("SELECT id FROM stores WHERE id = ? AND active = 1") : null;

        if ($store) {
            $store->execute([$storeId]);
        }

        if (!$store || !$store->fetchColumn()) {
            throw new CartException('Please choose a pickup store.');
        }
    }

    $note = cleanText($input['note'] ?? '', 'Note', 1, ORDER_NOTE_MAX_LENGTH, false);

    // Free the stock of orders that were never paid
    cancelExpiredOrders($pdo);

    $cartId = findCartId($pdo, false);

    if (!$cartId) {
        throw new CartException('Your cart is empty.', 409);
    }

    $pdo->beginTransaction();

    // Lock the cart: a double click cannot create two orders
    $pdo->prepare("SELECT id FROM carts WHERE id = ? FOR UPDATE")->execute([$cartId]);

    $cart = loadCartWithTotals($pdo, $cartId);

    if (!$cart['items']) {
        throw new CartException('Your cart is empty.', 409);
    }

    if ($cart['has_issues']) {
        throw new CartException('Some items in your cart are no longer available. Please review your cart.', 409);
    }

    if ($cart['coupon'] && !$cart['coupon']['valid']) {
        throw new CartException(
            'Your coupon cannot be used: ' . $cart['coupon']['message'] . ' Remove it from your cart to continue.',
            409
        );
    }

    // ----- Totals (all in cents, recalculated here; the page's numbers are never trusted)
    $subtotalCents = toCents($cart['subtotal']);
    $discountCents = toCents($cart['discount']);
    $payableCents = $subtotalCents - $discountCents;
    $shippingCents = shippingOptions($payableCents)[$methodId]['price_cents'];
    $grandCents = $payableCents + $shippingCents;

    // The total shown on screen must still be the real one (prices or stock may have changed)
    if (isset($input['expected_total']) && is_numeric($input['expected_total'])
        && toCents($input['expected_total']) !== $grandCents) {
        throw new CartException('The price of your order has changed. Please review it and try again.', 409);
    }

    // ----- Coupon use (counted atomically against its limit)
    $couponId = null;

    if ($cart['coupon']) {
        $couponId = evaluateCoupon($pdo, $cart['coupon']['code'], $subtotalCents)['coupon_id'];

        $use = $pdo->prepare(
            "UPDATE coupons SET usage_count = usage_count + 1
             WHERE id = ? AND (usage_limit IS NULL OR usage_count < usage_limit)"
        );
        $use->execute([$couponId]);

        if ($use->rowCount() !== 1) {
            throw new CartException('Your coupon has just reached its usage limit. Please remove it and try again.', 409);
        }
    }

    // ----- Address for delivery
    if ($newAddress) {
        $addressId = newUuid();

        $hasAddresses = $pdo->prepare("SELECT COUNT(*) FROM addresses WHERE user_id = ?");
        $hasAddresses->execute([$user['id']]);

        $pdo->prepare(
            "INSERT INTO addresses
                (id, user_id, recipient_name, phone, street, street_extra, city, region,
                 postal_code, country_code, is_default)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        )->execute([
            $addressId, $user['id'], $newAddress['recipient_name'], $newAddress['phone'],
            $newAddress['street'], $newAddress['street_extra'], $newAddress['city'],
            $newAddress['region'], $newAddress['postal_code'], $newAddress['country_code'],
            (int)((int)$hasAddresses->fetchColumn() === 0)
        ]);
    }

    // ----- Lines (prepared first because the VAT depends on them), with the coupon discount shared out between them
    $items = $cart['items'];
    $rxOverrides = is_array($input['prescriptions'] ?? null) ? $input['prescriptions'] : [];

    foreach ($items as &$item) {
        $chosenRx = array_key_exists($item['variant_id'], $rxOverrides)
            ? $rxOverrides[$item['variant_id']]
            : $item['prescription_id'];

        $validatedRx = validateCustomerPrescription($pdo, $user['id'], $chosenRx);

        if ($item['requires_prescription'] && !$validatedRx) {
            throw new CartException(
                "Please select a valid prescription for {$item['product_name']} before placing your order.",
                422
            );
        }

        $item['prescription_id'] = $validatedRx;
    }
    unset($item);

    usort($items, static function ($a, $b) {
        return strcmp($a['variant_id'], $b['variant_id']);   // fixed lock order
    });

    $lineCents = array_map(static function ($item) {
        return toCents($item['unit_price']) * $item['quantity'];
    }, $items);

    $lineDiscounts = splitDiscount($lineCents, $discountCents);

    $taxCents = orderVatCents($items, $lineCents, $lineDiscounts, $shippingCents);

    // ----- Order
    $orderId = newUuid();

    $pdo->prepare(
        "INSERT INTO orders
            (id, customer_id, billing_address_id, shipping_address_id, status, delivery_method,
             pickup_store_id, currency, subtotal, discount_total, shipping_total, tax_total,
             grand_total, coupon_id, customer_email, customer_note)
         VALUES (?, ?, ?, ?, 'pending', ?, ?, 'EUR', ?, ?, ?, ?, ?, ?, ?, ?)"
    )->execute([
        $orderId, $user['id'], $addressId, $addressId, $methodId, $storeId,
        fromCents($subtotalCents), fromCents($discountCents), fromCents($shippingCents),
        fromCents($taxCents), fromCents($grandCents),
        $couponId, $user['email'], $note
    ]);

    $numberQuery = $pdo->prepare("SELECT order_number FROM orders WHERE id = ?");
    $numberQuery->execute([$orderId]);
    $orderNumber = (int)$numberQuery->fetchColumn();

    $insertItem = $pdo->prepare(
        "INSERT INTO order_items
            (id, order_id, variant_id, product_name, sku, variant_description, quantity,
             unit_price, discount_total, line_total, prescription_id)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );

    foreach ($items as $i => $item) {

        $insertItem->execute([
            newUuid(), $orderId, $item['variant_id'], $item['product_name'], $item['sku'],
            ($item['variant_name'] && $item['variant_name'] !== 'Default') ? $item['variant_name'] : null,
            $item['quantity'], $item['unit_price'],
            fromCents($lineDiscounts[$i]), fromCents($lineCents[$i] - $lineDiscounts[$i]),
            $item['prescription_id']
        ]);

        // ----- Reserve the stock
        $taken = reserveVariantStock($pdo, $item['variant_id'], $item['quantity'], $storeId, $item['product_name']);

        foreach ($taken as [$inventoryId, $units]) {
            recordMovement($pdo, $inventoryId, 'reservation', $units, $orderId, "Reserved for order #$orderNumber");
        }
    }

    // ----- History, shipment and cart
    $pdo->prepare(
        "INSERT INTO order_status_history (order_id, old_status, new_status, note)
         VALUES (?, NULL, 'pending', 'Order placed')"
    )->execute([$orderId]);

    $pdo->prepare(
        "INSERT INTO shipments (id, order_id, carrier, status, shipping_cost) VALUES (?, ?, ?, 'pending', ?)"
    )->execute([newUuid(), $orderId, SHIPPING_METHODS[$methodId]['name'], fromCents($shippingCents)]);

    $pdo->prepare("DELETE FROM cart_items WHERE cart_id = ?")->execute([$cartId]);

    $pdo->commit();

    unset($_SESSION['coupon_code']);

    respond([
        'success' => true,
        'order' => [
            'id' => $orderId,
            'order_number' => $orderNumber,
            'grand_total' => fromCents($grandCents),
            'status' => 'pending'
        ]
    ], 201);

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

    respond(['success' => false, 'message' => 'We could not place your order. Please try again.'], 500);
}
