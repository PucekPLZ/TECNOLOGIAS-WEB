<?php

/*
|--------------------------------------------------------------------------
| Cart API
|--------------------------------------------------------------------------
| GET  php/cart.php                 -> full cart
| GET  php/cart.php?action=count    -> {count} for the navbar badge
| POST php/cart.php (JSON body)     -> {action: add|update|remove|clear,
|                                       variant_id, quantity}
|                                      -> {action: apply_coupon, code}
|                                      -> {action: remove_coupon}
| Every POST returns the updated cart (with discount, total and coupon).
|--------------------------------------------------------------------------
*/

require_once __DIR__ . '/session.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/cart_lib.php';
require_once __DIR__ . '/checkout_lib.php';   // only for releaseExpiredOrdersQuietly()

function respond(array $data, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

/* Quantity must be a whole number between 1 and the limit. */
function cleanQuantity($value): int
{
    if (is_string($value) && ctype_digit($value)) {
        $value = (int)$value;
    }

    if (!is_int($value) || $value < 1 || $value > CART_MAX_QUANTITY) {
        throw new CartException('Please choose a quantity between 1 and ' . CART_MAX_QUANTITY . '.');
    }

    return $value;
}

function cleanVariantId($value): string
{
    if (!is_string($value) || !preg_match('/^[0-9a-f-]{36}$/', $value)) {
        throw new CartException('Invalid product.');
    }

    return $value;
}

try {

    $method = $_SERVER['REQUEST_METHOD'];

    /*
    |----------------------------------------------------------------------
    | READ
    |----------------------------------------------------------------------
    */
    if ($method === 'GET') {

        $cartId = findCartId($pdo, false);

        if (($_GET['action'] ?? '') === 'count') {
            respond(['success' => true, 'count' => loadCart($pdo, $cartId)['item_count']]);
        }

        // Stock held by orders nobody paid in time is given back before the cart checks availability
        releaseExpiredOrdersQuietly($pdo);

        respond(['success' => true, 'cart' => loadCartWithTotals($pdo, $cartId)]);
    }

    if ($method !== 'POST') {
        respond(['success' => false, 'message' => 'Method not allowed.'], 405);
    }

    /*
    |----------------------------------------------------------------------
    | CHANGES
    | JSON bodies only: a form on another site cannot send this content
    | type without the browser's permission, which blocks forged requests.
    |----------------------------------------------------------------------
    */
    if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) {
        respond(['success' => false, 'message' => 'Unsupported content type.'], 415);
    }

    $input = json_decode(file_get_contents('php://input'), true);

    if (!is_array($input)) {
        respond(['success' => false, 'message' => 'Invalid request.'], 400);
    }

    $action = $input['action'] ?? '';

    if ($action === 'apply_coupon') {

        assertCouponAttemptsAllowed();

        $code = cleanCouponCode($input['code'] ?? null);

        $cartId = findCartId($pdo, false);
        $cart = loadCart($pdo, $cartId);

        if ($cart['item_count'] < 1) {
            throw new CartException('Add something to your cart before using a coupon.', 409);
        }

        $result = evaluateCoupon($pdo, $code, toCents($cart['subtotal']));

        if (!$result['valid']) {

            // Only wrong codes count as failed attempts, not "minimum not reached"
            if (!$result['found']) {
                registerFailedCouponAttempt();
            }

            throw new CartException($result['message'], 422);
        }

        $_SESSION['coupon_code'] = $result['code'];

        respond(['success' => true, 'cart' => loadCartWithTotals($pdo, $cartId)]);
    }

    if ($action === 'remove_coupon') {

        unset($_SESSION['coupon_code']);

        respond(['success' => true, 'cart' => loadCartWithTotals($pdo, findCartId($pdo, false))]);
    }

    if ($action === 'clear') {

        unset($_SESSION['coupon_code']);

        $cartId = findCartId($pdo, false);

        if ($cartId) {
            $pdo->prepare("DELETE FROM cart_items WHERE cart_id = ?")->execute([$cartId]);
        }

        respond(['success' => true, 'cart' => loadCartWithTotals($pdo, $cartId)]);
    }

    if (!in_array($action, ['add', 'update', 'remove', 'set_prescription'], true)) {
        respond(['success' => false, 'message' => 'Invalid action.'], 400);
    }

    $variantId = cleanVariantId($input['variant_id'] ?? null);

    /* SET PRESCRIPTION */
    if ($action === 'set_prescription') {
        $userId = sessionUserId($pdo);
        $prescriptionId = validateCustomerPrescription($pdo, $userId, $input['prescription_id'] ?? null);

        $cartId = findCartId($pdo, false);
        if (!$cartId) {
            throw new CartException('Your cart is empty.', 404);
        }

        $updated = $pdo->prepare("UPDATE cart_items SET prescription_id = ? WHERE cart_id = ? AND variant_id = ?");
        $updated->execute([$prescriptionId, $cartId, $variantId]);

        if ($updated->rowCount() === 0) {
            $exists = $pdo->prepare("SELECT id FROM cart_items WHERE cart_id = ? AND variant_id = ?");
            $exists->execute([$cartId, $variantId]);
            if (!$exists->fetchColumn()) {
                throw new CartException('This product is not in your cart.', 404);
            }
        }

        $pdo->prepare("UPDATE carts SET updated_at = CURRENT_TIMESTAMP(6) WHERE id = ?")->execute([$cartId]);

        respond(['success' => true, 'cart' => loadCartWithTotals($pdo, $cartId)]);
    }

    /* REMOVE */
    if ($action === 'remove') {

        $cartId = findCartId($pdo, false);

        if ($cartId) {
            $pdo->prepare("DELETE FROM cart_items WHERE cart_id = ? AND variant_id = ?")
                ->execute([$cartId, $variantId]);
        }

        respond(['success' => true, 'cart' => loadCartWithTotals($pdo, $cartId)]);
    }

    /* ADD / UPDATE */
    $quantity = cleanQuantity($input['quantity'] ?? null);
    $hasPrescriptionInput = array_key_exists('prescription_id', $input);
    $prescriptionId = $hasPrescriptionInput
        ? validateCustomerPrescription($pdo, sessionUserId($pdo), $input['prescription_id'])
        : null;

    $stock = variantAvailability($pdo, $variantId);

    if (!$stock) {
        throw new CartException('This product is not available.', 404);
    }

    if ($stock['available'] < 1) {
        throw new CartException('This product is out of stock.', 409);
    }

    $cartId = findCartId($pdo, true);

    $pdo->beginTransaction();

    $lineQuery = $pdo->prepare(
        "SELECT quantity FROM cart_items WHERE cart_id = ? AND variant_id = ? FOR UPDATE"
    );
    $lineQuery->execute([$cartId, $variantId]);
    $current = $lineQuery->fetchColumn();

    if ($action === 'update' && $current === false) {
        throw new CartException('This product is not in your cart.', 404);
    }

    $newQuantity = $action === 'add' ? ((int)$current) + $quantity : $quantity;

    if ($newQuantity > $stock['max_quantity']) {
        $inCart = (int)$current;
        $message = ($action === 'add' && $inCart > 0)
            ? "You already have $inCart in your cart. The maximum for this product is {$stock['max_quantity']}."
            : "Only {$stock['max_quantity']} available.";

        throw new CartException($message, 409);
    }

    if ($current === false) {
        $countQuery = $pdo->prepare("SELECT COUNT(*) FROM cart_items WHERE cart_id = ?");
        $countQuery->execute([$cartId]);

        if ((int)$countQuery->fetchColumn() >= CART_MAX_LINES) {
            throw new CartException('Your cart is full. Please remove a product first.', 409);
        }

        $pdo->prepare(
            "INSERT INTO cart_items (id, cart_id, variant_id, quantity, prescription_id) VALUES (?, ?, ?, ?, ?)"
        )->execute([newUuid(), $cartId, $variantId, $newQuantity, $prescriptionId]);

    } else {
        if ($hasPrescriptionInput) {
            $pdo->prepare("UPDATE cart_items SET quantity = ?, prescription_id = ? WHERE cart_id = ? AND variant_id = ?")
                ->execute([$newQuantity, $prescriptionId, $cartId, $variantId]);
        } else {
            $pdo->prepare("UPDATE cart_items SET quantity = ? WHERE cart_id = ? AND variant_id = ?")
                ->execute([$newQuantity, $cartId, $variantId]);
        }
    }

    $pdo->prepare("UPDATE carts SET updated_at = CURRENT_TIMESTAMP(6) WHERE id = ?")->execute([$cartId]);

    $pdo->commit();

    respond(['success' => true, 'cart' => loadCartWithTotals($pdo, $cartId)]);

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

    respond(['success' => false, 'message' => 'Something went wrong with your cart. Please try again.'], 500);
}
