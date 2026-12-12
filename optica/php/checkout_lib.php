<?php

/*
|--------------------------------------------------------------------------
| Checkout library (no output; shared by checkout.php, orders.php and the
| payment step)
|--------------------------------------------------------------------------
| Stock life cycle of an order:
|   1. placed          -> reserved_quantity goes up   (movement "reservation")
|   2. paid            -> quantity and reserved go down (movement "sale")
|   3. expired/failed  -> reserved goes down again    (movement "reservation_release")
| Every reservation is recorded per inventory row in inventory_movements, so
| step 2 and 3 can always find out exactly what was reserved and where.
|--------------------------------------------------------------------------
*/

require_once __DIR__ . '/cart_lib.php';
require_once __DIR__ . '/shop_config.php';

/* ---------- Text and address validation ---------- */

function textLength(string $text): int
{
    return (int)preg_match_all('/./us', $text);
}

/* Trim and check a text field. Returns null for an empty optional field. */
function cleanText($value, string $label, int $min, int $max, bool $required = true): ?string
{
    $text = is_string($value) ? trim($value) : '';

    if ($text === '') {
        if ($required) {
            throw new CartException("$label is required.");
        }
        return null;
    }

    if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $text)) {
        throw new CartException("$label contains invalid characters.");
    }

    if (!preg_match('//u', $text) || textLength($text) < $min || textLength($text) > $max) {
        throw new CartException("$label must be between $min and $max characters.");
    }

    return $text;
}

/* Validate a new delivery address typed by the customer. */
function validateAddress($input): array
{
    if (!is_array($input)) {
        throw new CartException('Please enter your delivery address.');
    }

    $country = strtoupper(trim((string)($input['country_code'] ?? 'ES')));

    if (!isset(SHIPPING_COUNTRIES[$country])) {
        throw new CartException('We do not deliver to that country.');
    }

    $postal = trim((string)($input['postal_code'] ?? ''));

    // Spanish postcodes: 5 digits, province code 01-52
    if ($country === 'ES' && !preg_match('/^(0[1-9]|[1-4][0-9]|5[0-2])[0-9]{3}$/', $postal)) {
        throw new CartException('Please enter a valid 5-digit Spanish postal code.');
    }

    $phone = cleanText($input['phone'] ?? '', 'Phone', 6, 30, false);

    if ($phone !== null && !preg_match('/^[0-9 +().-]{6,30}$/', $phone)) {
        throw new CartException('Please enter a valid phone number.');
    }

    return [
        'recipient_name' => cleanText($input['recipient_name'] ?? '', 'Full name', 2, 160),
        'phone' => $phone,
        'street' => cleanText($input['street'] ?? '', 'Address', 3, 180),
        'street_extra' => cleanText($input['street_extra'] ?? '', 'Address line 2', 1, 180, false),
        'city' => cleanText($input['city'] ?? '', 'City', 2, 100),
        'region' => cleanText($input['region'] ?? '', 'Province', 2, 100, false),
        'postal_code' => $postal,
        'country_code' => $country
    ];
}

/* ---------- Money ---------- */

/* Price of each delivery method for goods worth $payableCents. */
function shippingOptions(int $payableCents): array
{
    $options = [];

    foreach (SHIPPING_METHODS as $id => $method) {
        $free = $method['free_over_cents'] !== null && $payableCents >= $method['free_over_cents'];

        $options[$id] = [
            'id' => $id,
            'name' => $method['name'],
            'description' => $method['description'],
            'needs_address' => $method['needs_address'],
            'price_cents' => $free ? 0 : $method['price_cents'],
            'free_over' => $method['free_over_cents'] !== null ? fromCents($method['free_over_cents']) : null
        ];
    }

    return $options;
}

/* VAT contained in a VAT-inclusive amount, for a given rate in percent. */
function includedVatCents(int $grossCents, int $ratePercent): int
{
    return (int)round($grossCents * $ratePercent / (100 + $ratePercent));
}

/* VAT rate (percent) of a product type; see shop_config.php. */
function vatRateForProductType(?string $productType): int
{
    return VAT_RATE_BY_PRODUCT_TYPE[$productType] ?? VAT_RATE_DEFAULT_PERCENT;
}

/*
 * Total VAT of an order, in cents. Every line is taxed at the rate of its
 * product type, on its value after the coupon discount; the delivery charge
 * is taxed at the shipping rate. Prices are VAT-inclusive, so this is the VAT
 * already contained in the grand total.
 */
function orderVatCents(array $items, array $lineCents, array $lineDiscounts, int $shippingCents): int
{
    $vat = includedVatCents($shippingCents, VAT_RATE_SHIPPING_PERCENT);

    foreach ($items as $i => $item) {
        $vat += includedVatCents(
            $lineCents[$i] - $lineDiscounts[$i],
            vatRateForProductType($item['product_type'] ?? null)
        );
    }

    return $vat;
}

/*
 * Share a discount between order lines in proportion to their value,
 * to the cent (largest remainder), so the parts always add up exactly.
 */
function splitDiscount(array $lineCents, int $discountCents): array
{
    $total = array_sum($lineCents);
    $count = count($lineCents);

    if ($discountCents <= 0 || $total <= 0) {
        return array_fill(0, $count, 0);
    }

    $shares = [];
    $fractions = [];
    $assigned = 0;

    foreach ($lineCents as $i => $cents) {
        $exact = $discountCents * $cents / $total;
        $shares[$i] = (int)floor($exact);
        $fractions[$i] = $exact - $shares[$i];
        $assigned += $shares[$i];
    }

    $left = $discountCents - $assigned;
    arsort($fractions);

    foreach (array_keys($fractions) as $i) {
        if ($left <= 0) {
            break;
        }
        $shares[$i]++;
        $left--;
    }

    ksort($shares);

    return array_values($shares);
}

/* ---------- Stock ---------- */

/*
 * Reserve stock for one cart line. Takes it from the stores with the most
 * available units first, or only from $storeId for store pickup.
 * Rows are locked, so two orders can never reserve the same last unit.
 * Returns [[inventory_id, quantity], ...].
 */
function reserveVariantStock(PDO $pdo, string $variantId, int $quantity, ?int $storeId, string $productName): array
{
    $sql = "SELECT id, quantity, reserved_quantity FROM inventory WHERE variant_id = ?"
         . ($storeId !== null ? " AND store_id = ?" : "")
         . " ORDER BY (quantity - reserved_quantity) DESC, id ASC FOR UPDATE";

    $query = $pdo->prepare($sql);
    $query->execute($storeId !== null ? [$variantId, $storeId] : [$variantId]);

    $remaining = $quantity;
    $taken = [];

    foreach ($query->fetchAll() as $row) {

        $available = max(0, (int)$row['quantity'] - (int)$row['reserved_quantity']);
        $take = min($available, $remaining);

        if ($take > 0) {
            $taken[] = [(int)$row['id'], $take];
            $remaining -= $take;
        }

        if ($remaining === 0) {
            break;
        }
    }

    if ($remaining > 0) {
        throw new CartException(
            $storeId !== null
                ? "Not enough stock of $productName in the selected store."
                : "Not enough stock of $productName.",
            409
        );
    }

    $update = $pdo->prepare("UPDATE inventory SET reserved_quantity = reserved_quantity + ? WHERE id = ?");

    foreach ($taken as [$inventoryId, $units]) {
        $update->execute([$units, $inventoryId]);
    }

    return $taken;
}

function recordMovement(PDO $pdo, int $inventoryId, string $type, int $change, string $orderId, string $note): void
{
    $pdo->prepare(
        "INSERT INTO inventory_movements
            (inventory_id, movement_type, quantity_change, reference_type, reference_id, notes)
         VALUES (?, ?, ?, 'order', ?, ?)"
    )->execute([$inventoryId, $type, $change, $orderId, $note]);
}

/* Units still reserved for an order, per inventory row. Call inside a transaction. */
function reservedForOrder(PDO $pdo, string $orderId): array
{
    $query = $pdo->prepare(
        "SELECT inventory_id, SUM(quantity_change) AS reserved
         FROM inventory_movements
         WHERE reference_type = 'order' AND reference_id = ?
           AND movement_type IN ('reservation', 'reservation_release')
         GROUP BY inventory_id
         HAVING reserved > 0
         ORDER BY inventory_id"
    );
    $query->execute([$orderId]);

    return $query->fetchAll();
}

/* Give back everything still reserved for an order. Call inside a transaction. */
function releaseOrderStock(PDO $pdo, string $orderId, string $note): void
{
    $update = $pdo->prepare(
        "UPDATE inventory SET reserved_quantity = GREATEST(reserved_quantity - ?, 0) WHERE id = ?"
    );

    foreach (reservedForOrder($pdo, $orderId) as $row) {
        $units = (int)$row['reserved'];

        $update->execute([$units, $row['inventory_id']]);
        recordMovement($pdo, (int)$row['inventory_id'], 'reservation_release', -$units, $orderId, $note);
    }
}

/*
 * Cancel orders that were not paid in time, freeing their stock and the
 * coupon use. Called whenever someone reaches the checkout; a scheduled job
 * could call it too.
 */
function cancelExpiredOrders(PDO $pdo): int
{
    $expired = $pdo->query(
        "SELECT o.id FROM orders o
         WHERE o.status = 'pending'
           AND o.placed_at < DATE_SUB(NOW(6), INTERVAL " . (int)ORDER_PAYMENT_WINDOW_MINUTES . " MINUTE)
           AND NOT EXISTS (SELECT 1 FROM payments p
                           WHERE p.order_id = o.id AND p.status IN ('authorized', 'paid'))
         LIMIT 50"
    )->fetchAll(PDO::FETCH_COLUMN);

    $cancelled = 0;

    foreach ($expired as $orderId) {

        $pdo->beginTransaction();

        try {
            $lock = $pdo->prepare("SELECT status, coupon_id FROM orders WHERE id = ? FOR UPDATE");
            $lock->execute([$orderId]);
            $order = $lock->fetch();

            // Someone may have paid or cancelled it since the list was read
            if ($order && $order['status'] === 'pending') {

                releaseOrderStock($pdo, $orderId, 'Order not paid in time');

                if ($order['coupon_id']) {
                    $pdo->prepare("UPDATE coupons SET usage_count = GREATEST(usage_count - 1, 0) WHERE id = ?")
                        ->execute([$order['coupon_id']]);
                }

                $pdo->prepare("UPDATE shipments SET status = 'cancelled' WHERE order_id = ?")->execute([$orderId]);
                $pdo->prepare("UPDATE orders SET status = 'cancelled' WHERE id = ?")->execute([$orderId]);
                $cancelled++;
            }

            $pdo->commit();

        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('cancelExpiredOrders: ' . $e->getMessage());
        }
    }

    return $cancelled;
}

/*
 * Run cancelExpiredOrders() without ever breaking the page that calls it.
 * Public pages (catalog, cart, orders) call this so stock reserved by orders
 * that were never paid does not stay blocked until the next checkout.
 */
function releaseExpiredOrdersQuietly(PDO $pdo): void
{
    try {
        cancelExpiredOrders($pdo);
    } catch (Throwable $e) {
        error_log('releaseExpiredOrdersQuietly: ' . $e->getMessage());
    }
}

/*
 * Payment received: turn the reservation of an order into a real sale.
 * Quantity and reserved both go down, and the inventory_movements show a
 * "reservation_release" (the reservation is closed, so a later cancel can
 * never release it twice) plus a "sale" (the stock really leaves).
 * Call inside a transaction, with the order row locked.
 */
function convertReservationToSale(PDO $pdo, string $orderId, int $orderNumber): void
{
    $update = $pdo->prepare(
        "UPDATE inventory
         SET quantity = quantity - ?, reserved_quantity = reserved_quantity - ?
         WHERE id = ? AND quantity >= ? AND reserved_quantity >= ?"
    );

    foreach (reservedForOrder($pdo, $orderId) as $row) {
        $units = (int)$row['reserved'];
        $inventoryId = (int)$row['inventory_id'];

        $update->execute([$units, $units, $inventoryId, $units, $units]);

        // Never let the stock numbers drift: if the row cannot cover it, stop and roll back
        if ($update->rowCount() !== 1) {
            throw new RuntimeException("Inventory row $inventoryId cannot cover order #$orderNumber.");
        }

        recordMovement($pdo, $inventoryId, 'reservation_release', -$units, $orderId, "Paid: order #$orderNumber");
        recordMovement($pdo, $inventoryId, 'sale', -$units, $orderId, "Sold in order #$orderNumber");
    }
}
