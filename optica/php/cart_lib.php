<?php

/*
|--------------------------------------------------------------------------
| Cart library (no output; shared by cart.php, coupons and checkout)
|--------------------------------------------------------------------------
| - Guests have a cart identified by a random token kept in the PHP session.
| - Logged-in customers have a cart linked to their user ID.
| - When a guest logs in, the guest cart is merged into the customer's cart
|   the first time any cart function runs (authentication.php is untouched).
| - Prices are never stored in the cart: they are read from the product
|   variants every time, so the cart always shows the current price.
|--------------------------------------------------------------------------
*/

const CART_MAX_QUANTITY = 10;   // units of one variant per order
const CART_MAX_LINES = 20;      // different variants per cart

class CartException extends Exception
{
    public int $status;

    public function __construct(string $message, int $status = 422)
    {
        parent::__construct($message);
        $this->status = $status;
    }
}

function newUuid(): string
{
    $data = random_bytes(16);

    $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
    $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);

    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
}

function toCents($amount): int
{
    return (int)round((float)$amount * 100);
}

function fromCents(int $cents): float
{
    return round($cents / 100, 2);
}

function validateCustomerPrescription(PDO $pdo, ?string $userId, $prescriptionId): ?string
{
    if ($prescriptionId === null || $prescriptionId === '') {
        return null;
    }

    if (!$userId) {
        throw new CartException('Please log in to attach a prescription.', 401);
    }

    if (!is_string($prescriptionId) || !preg_match('/^[0-9a-f-]{36}$/', $prescriptionId)) {
        throw new CartException('Invalid prescription selection.');
    }

    $query = $pdo->prepare(
        "SELECT id, (expires_at IS NOT NULL AND expires_at < CURDATE()) AS is_expired
         FROM prescriptions
         WHERE id = ? AND customer_id = ?"
    );
    $query->execute([$prescriptionId, $userId]);
    $row = $query->fetch();

    if (!$row) {
        throw new CartException('Selected prescription was not found.', 404);
    }

    if ((int)$row['is_expired'] === 1) {
        throw new CartException('The selected prescription has expired. Please add a valid prescription.');
    }

    return $row['id'];
}

/* ID of the logged-in customer, or null for guests. */
function sessionUserId(PDO $pdo): ?string
{
    if (empty($_SESSION['user_id'])) {
        return null;
    }

    $query = $pdo->prepare("SELECT id FROM users WHERE id = ? AND status = 'active'");
    $query->execute([$_SESSION['user_id']]);

    return $query->fetchColumn() ?: null;
}

/*
 * Stock the shop can sell for one variant (all stores together),
 * or null when the variant or its product is not on sale.
 */
function variantAvailability(PDO $pdo, string $variantId): ?array
{
    $query = $pdo->prepare(
        "SELECT v.id, v.sku, v.price,
                COALESCE(SUM(GREATEST(i.quantity - i.reserved_quantity, 0)), 0) AS available
         FROM product_variants v
         JOIN products p ON p.id = v.product_id AND p.status = 'active'
         LEFT JOIN inventory i ON i.variant_id = v.id
         WHERE v.id = ? AND v.active = 1
         GROUP BY v.id, v.sku, v.price"
    );
    $query->execute([$variantId]);

    $row = $query->fetch();

    if (!$row) {
        return null;
    }

    $row['available'] = (int)$row['available'];
    $row['max_quantity'] = min(CART_MAX_QUANTITY, $row['available']);

    return $row;
}

/* Move the session's guest cart into the customer's cart. */
function mergeGuestCart(PDO $pdo, string $userId): void
{
    $token = $_SESSION['cart_token'] ?? null;

    if (!$token) {
        return;
    }

    unset($_SESSION['cart_token']);

    $guestQuery = $pdo->prepare("SELECT id FROM carts WHERE session_token = ? AND user_id IS NULL");
    $guestQuery->execute([$token]);
    $guestId = $guestQuery->fetchColumn();

    if (!$guestId) {
        return;
    }

    $userQuery = $pdo->prepare("SELECT id FROM carts WHERE user_id = ? ORDER BY updated_at DESC LIMIT 1");
    $userQuery->execute([$userId]);
    $userCartId = $userQuery->fetchColumn();

    $pdo->beginTransaction();

    try {

        if (!$userCartId) {
            // The customer has no cart yet: the guest cart simply becomes theirs
            $pdo->prepare("UPDATE carts SET user_id = ?, session_token = NULL WHERE id = ?")
                ->execute([$userId, $guestId]);

            $pdo->commit();
            return;
        }

        $items = $pdo->prepare("SELECT variant_id, quantity, prescription_id FROM cart_items WHERE cart_id = ?");
        $items->execute([$guestId]);

        $existing = $pdo->prepare("SELECT quantity, prescription_id FROM cart_items WHERE cart_id = ? AND variant_id = ?");
        $lineCount = $pdo->prepare("SELECT COUNT(*) FROM cart_items WHERE cart_id = ?");

        foreach ($items->fetchAll() as $item) {

            $stock = variantAvailability($pdo, $item['variant_id']);

            if (!$stock || $stock['max_quantity'] < 1) {
                continue;
            }

            $existing->execute([$userCartId, $item['variant_id']]);
            $currentRow = $existing->fetch();

            if (!$currentRow) {
                $lineCount->execute([$userCartId]);

                if ((int)$lineCount->fetchColumn() >= CART_MAX_LINES) {
                    continue;
                }

                $pdo->prepare(
                    "INSERT INTO cart_items (id, cart_id, variant_id, quantity, prescription_id) VALUES (?, ?, ?, ?, ?)"
                )->execute([
                    newUuid(), $userCartId, $item['variant_id'],
                    min((int)$item['quantity'], $stock['max_quantity']),
                    $item['prescription_id']
                ]);

            } else {
                $pdo->prepare("UPDATE cart_items SET quantity = ?, prescription_id = COALESCE(prescription_id, ?) WHERE cart_id = ? AND variant_id = ?")
                    ->execute([
                        min((int)$currentRow['quantity'] + (int)$item['quantity'], $stock['max_quantity']),
                        $item['prescription_id'],
                        $userCartId, $item['variant_id']
                    ]);
            }
        }

        $pdo->prepare("DELETE FROM cart_items WHERE cart_id = ?")->execute([$guestId]);
        $pdo->prepare("DELETE FROM carts WHERE id = ?")->execute([$guestId]);

        // Touch the customer's cart so it stays the most recent one
        $pdo->prepare("UPDATE carts SET updated_at = CURRENT_TIMESTAMP(6) WHERE id = ?")
            ->execute([$userCartId]);

        $pdo->commit();

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/*
 * ID of the current cart. With $create = false it returns null when the
 * visitor has no cart yet (so merely browsing never creates rows).
 */
function findCartId(PDO $pdo, bool $create): ?string
{
    $userId = sessionUserId($pdo);

    if ($userId) {

        mergeGuestCart($pdo, $userId);

        $query = $pdo->prepare("SELECT id FROM carts WHERE user_id = ? ORDER BY updated_at DESC LIMIT 1");
        $query->execute([$userId]);
        $cartId = $query->fetchColumn();

        if ($cartId) {
            return $cartId;
        }

        if (!$create) {
            return null;
        }

        $cartId = newUuid();
        $pdo->prepare("INSERT INTO carts (id, user_id) VALUES (?, ?)")->execute([$cartId, $userId]);

        return $cartId;
    }

    $token = $_SESSION['cart_token'] ?? null;

    if ($token) {
        $query = $pdo->prepare("SELECT id FROM carts WHERE session_token = ? AND user_id IS NULL");
        $query->execute([$token]);
        $cartId = $query->fetchColumn();

        if ($cartId) {
            return $cartId;
        }
    }

    if (!$create) {
        return null;
    }

    $token = bin2hex(random_bytes(32));
    $cartId = newUuid();

    $pdo->prepare("INSERT INTO carts (id, session_token) VALUES (?, ?)")->execute([$cartId, $token]);
    $_SESSION['cart_token'] = $token;

    return $cartId;
}

/*
 * Cart contents with current prices, stock problems and totals.
 * Lines that are no longer on sale are shown with an "issue" and are
 * left out of the subtotal; checkout must refuse a cart with issues.
 */
function loadCart(PDO $pdo, ?string $cartId): array
{
    $empty = [
        'items' => [],
        'item_count' => 0,
        'subtotal' => 0.0,
        'has_issues' => false
    ];

    if (!$cartId) {
        return $empty;
    }

    $query = $pdo->prepare(
        "SELECT ci.variant_id, ci.quantity, ci.prescription_id,
                pr.issued_at AS rx_issued_at, pr.expires_at AS rx_expires_at,
                pr.prescriber_name AS rx_prescriber,
                (pr.expires_at IS NOT NULL AND pr.expires_at < CURDATE()) AS rx_expired,
                od.sphere AS rx_od_sphere, oi_eye.sphere AS rx_oi_sphere,
                v.sku, v.variant_name, v.price, v.compare_at_price, v.active AS variant_active,
                p.name AS product_name, p.slug, p.status AS product_status,
                p.requires_prescription, p.product_type, b.name AS brand_name,
                COALESCE(
                    (SELECT im.image_url FROM product_images im
                      WHERE im.variant_id = v.id ORDER BY im.sort_order ASC LIMIT 1),
                    (SELECT im.image_url FROM product_images im
                      WHERE im.product_id = p.id AND im.variant_id IS NULL
                      ORDER BY im.is_primary DESC, im.sort_order ASC LIMIT 1)
                ) AS image_url,
                COALESCE(st.available, 0) AS available
         FROM cart_items ci
         JOIN product_variants v ON v.id = ci.variant_id
         JOIN products p ON p.id = v.product_id
         LEFT JOIN brands b ON b.id = p.brand_id
         LEFT JOIN prescriptions pr ON pr.id = ci.prescription_id
         LEFT JOIN prescription_eyes od ON od.prescription_id = pr.id AND od.eye = 'OD'
         LEFT JOIN prescription_eyes oi_eye ON oi_eye.prescription_id = pr.id AND oi_eye.eye = 'OI'
         LEFT JOIN (
             SELECT variant_id, SUM(GREATEST(quantity - reserved_quantity, 0)) AS available
             FROM inventory GROUP BY variant_id
         ) st ON st.variant_id = v.id
         WHERE ci.cart_id = ?
         ORDER BY ci.added_at ASC, ci.id ASC"
    );
    $query->execute([$cartId]);

    $items = [];
    $subtotalCents = 0;
    $itemCount = 0;
    $hasIssues = false;

    foreach ($query->fetchAll() as $row) {

        $quantity = (int)$row['quantity'];
        $available = (int)$row['available'];
        $maxQuantity = min(CART_MAX_QUANTITY, $available);

        $issue = null;
        $issueMessage = null;

        if (!$row['variant_active'] || $row['product_status'] !== 'active') {
            $issue = 'unavailable';
            $issueMessage = 'This product is no longer available.';
        } elseif ($available < 1) {
            $issue = 'out_of_stock';
            $issueMessage = 'This product is out of stock.';
        } elseif ($quantity > $maxQuantity) {
            $issue = 'insufficient_stock';
            $issueMessage = "Only $maxQuantity available. Please lower the quantity.";
        }

        $unitCents = toCents($row['price']);
        $lineCents = $unitCents * $quantity;

        if ($issue === null) {
            $subtotalCents += $lineCents;
            $itemCount += $quantity;
        } else {
            $hasIssues = true;
        }

        $prescription = null;
        if ($row['prescription_id'] && $row['rx_issued_at']) {
            $odFmt = $row['rx_od_sphere'] !== null ? sprintf('%+.2f', (float)$row['rx_od_sphere']) : '—';
            $oiFmt = $row['rx_oi_sphere'] !== null ? sprintf('%+.2f', (float)$row['rx_oi_sphere']) : '—';
            $prescription = [
                'id' => $row['prescription_id'],
                'issued_at' => $row['rx_issued_at'],
                'expires_at' => $row['rx_expires_at'],
                'is_expired' => (bool)$row['rx_expired'],
                'label' => "{$row['rx_issued_at']} · " . ($row['rx_prescriber'] ?: 'Self-entered') . " (OD $odFmt / OI $oiFmt)"
            ];
        }

        $items[] = [
            'variant_id' => $row['variant_id'],
            'sku' => $row['sku'],
            'product_name' => $row['product_name'],
            'slug' => $row['slug'],
            'brand' => $row['brand_name'],
            'variant_name' => $row['variant_name'],
            'image' => $row['image_url'],
            'requires_prescription' => (bool)$row['requires_prescription'],
            'product_type' => $row['product_type'],
            'prescription_id' => $row['prescription_id'],
            'prescription' => $prescription,
            'unit_price' => fromCents($unitCents),
            'compare_at_price' => $row['compare_at_price'] !== null ? (float)$row['compare_at_price'] : null,
            'quantity' => $quantity,
            'line_total' => fromCents($lineCents),
            'available' => $available,
            'max_quantity' => $maxQuantity,
            'issue' => $issue,
            'issue_message' => $issueMessage
        ];
    }

    return [
        'items' => $items,
        'item_count' => $itemCount,
        'subtotal' => fromCents($subtotalCents),
        'has_issues' => $hasIssues
    ];
}

/*
|--------------------------------------------------------------------------
| Coupons
|--------------------------------------------------------------------------
| - One coupon at a time, kept in the PHP session (the carts table has no
|   coupon column), so it works for guests and customers alike.
| - It is evaluated again every time the cart is read, so a coupon that
|   expires or stops meeting its minimum shows up as invalid, never as a
|   stale discount.
| - usage_count is NOT changed here: checkout increases it when an order
|   is placed.
|--------------------------------------------------------------------------
*/

const COUPON_MAX_FAILED_ATTEMPTS = 10;   // wrong codes allowed ...
const COUPON_ATTEMPT_WINDOW = 600;       // ... within this many seconds

function formatEuros(int $cents): string
{
    return number_format($cents / 100, 2, ',', '.') . ' €';
}

/* Trim, upper-case and validate a code typed by the visitor. */
function cleanCouponCode($value): string
{
    $code = strtoupper(trim(is_string($value) ? $value : ''));

    if (!preg_match('/^[A-Z0-9_-]{3,40}$/', $code)) {
        throw new CartException('Please enter a valid coupon code.');
    }

    return $code;
}

/* Refuse further attempts after too many wrong codes in a short time. */
function assertCouponAttemptsAllowed(): void
{
    $now = time();
    $recent = array_filter(
        $_SESSION['coupon_failures'] ?? [],
        static function ($time) use ($now) {
            return $time > $now - COUPON_ATTEMPT_WINDOW;
        }
    );

    $_SESSION['coupon_failures'] = array_values($recent);

    if (count($recent) >= COUPON_MAX_FAILED_ATTEMPTS) {
        throw new CartException('Too many attempts. Please wait a few minutes and try again.', 429);
    }
}

function registerFailedCouponAttempt(): void
{
    $_SESSION['coupon_failures'][] = time();
}

/*
 * Check a coupon against the cart's subtotal (in cents).
 * Always returns: valid, found, message, code, name, description,
 * discount_type, discount_value, coupon_id, discount_cents.
 */
function evaluateCoupon(PDO $pdo, string $code, int $subtotalCents): array
{
    $result = [
        'valid' => false, 'found' => false, 'message' => 'This coupon code is not valid.',
        'code' => $code, 'name' => null, 'description' => null,
        'discount_type' => null, 'discount_value' => null,
        'coupon_id' => null, 'discount_cents' => 0
    ];

    // Dates are compared inside MySQL so PHP's time zone cannot shift them
    $query = $pdo->prepare(
        "SELECT c.id, c.code, c.usage_limit, c.usage_count, c.min_order_amount,
                c.active AS coupon_active,
                p.name, p.description, p.discount_type, p.discount_value,
                p.active AS promo_active,
                (p.starts_at <= NOW(6)) AS started,
                (p.ends_at >= NOW(6)) AS not_ended
         FROM coupons c
         JOIN promotions p ON p.id = c.promotion_id
         WHERE c.code = ?"
    );
    $query->execute([$code]);
    $row = $query->fetch();

    // Unknown or switched off: same answer, so codes cannot be probed
    if (!$row || !$row['coupon_active'] || !$row['promo_active']) {
        return $result;
    }

    $result['found'] = true;
    $result['code'] = $row['code'];
    $result['name'] = $row['name'];
    $result['description'] = $row['description'];
    $result['discount_type'] = $row['discount_type'];
    $result['discount_value'] = (float)$row['discount_value'];
    $result['coupon_id'] = $row['id'];

    if (!$row['started']) {
        $result['message'] = 'This coupon is not valid yet.';
        return $result;
    }

    if (!$row['not_ended']) {
        $result['message'] = 'This coupon has expired.';
        return $result;
    }

    if ($row['usage_limit'] !== null && (int)$row['usage_count'] >= (int)$row['usage_limit']) {
        $result['message'] = 'This coupon has reached its usage limit.';
        return $result;
    }

    if ($subtotalCents < 1) {
        $result['message'] = 'Add something to your cart to use a coupon.';
        return $result;
    }

    $minimumCents = toCents($row['min_order_amount']);

    if ($subtotalCents < $minimumCents) {
        $result['message'] = 'Add ' . formatEuros($minimumCents - $subtotalCents)
            . ' more to use this coupon (minimum order ' . formatEuros($minimumCents) . ').';
        return $result;
    }

    // Percent or fixed amount, never more than the subtotal
    $discountCents = $row['discount_type'] === 'percent'
        ? (int)round($subtotalCents * (float)$row['discount_value'] / 100)
        : toCents($row['discount_value']);

    $result['valid'] = true;
    $result['message'] = null;
    $result['discount_cents'] = min($discountCents, $subtotalCents);

    return $result;
}

/*
 * The cart plus its discount and total (shipping is added at checkout).
 * "coupon" is null when none is applied; otherwise it says whether it
 * still counts ("valid") and why not.
 */
function loadCartWithTotals(PDO $pdo, ?string $cartId): array
{
    $cart = loadCart($pdo, $cartId);

    $subtotalCents = toCents($cart['subtotal']);
    $discountCents = 0;
    $coupon = null;

    $code = $_SESSION['coupon_code'] ?? null;

    if ($code && $cart['items']) {

        $result = evaluateCoupon($pdo, $code, $subtotalCents);

        $coupon = [
            'code' => $result['code'],
            'name' => $result['name'],
            'description' => $result['description'],
            'discount_type' => $result['discount_type'],
            'discount_value' => $result['discount_value'],
            'valid' => $result['valid'],
            'message' => $result['message'],
            'discount' => fromCents($result['discount_cents'])
        ];

        $discountCents = $result['discount_cents'];
    }

    $cart['discount'] = fromCents($discountCents);
    $cart['total'] = fromCents(max(0, $subtotalCents - $discountCents));
    $cart['coupon'] = $coupon;

    return $cart;
}
