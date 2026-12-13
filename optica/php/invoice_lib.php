<?php

/*
|--------------------------------------------------------------------------
| Invoice PDF & Email helper (shared by invoice.php and payment.php)
|--------------------------------------------------------------------------
*/

require_once __DIR__ . '/checkout_lib.php';
require_once __DIR__ . '/pdf_lib.php';
require_once __DIR__ . '/mail_lib.php';

function formatMoneyEur(float $amount): string
{
    return number_format($amount, 2, ',', '.') . ' €';
}

function loadOrderInvoiceData(PDO $pdo, string $userId, int $orderNumber): ?array
{
    $query = $pdo->prepare(
        "SELECT o.*, c.code AS coupon_code,
                DATE_FORMAT(o.placed_at, '%Y-%m-%d %H:%i') AS placed_label,
                u.first_name, u.last_name,
                st.name AS store_name, st.street AS store_street,
                st.city AS store_city, st.postal_code AS store_postal_code
         FROM orders o
         JOIN users u ON u.id = o.customer_id
         LEFT JOIN coupons c ON c.id = o.coupon_id
         LEFT JOIN stores st ON st.id = o.pickup_store_id
         WHERE o.order_number = ? AND o.customer_id = ?"
    );
    $query->execute([$orderNumber, $userId]);
    $order = $query->fetch();

    if (!$order) {
        return null;
    }

    $itemsQuery = $pdo->prepare(
        "SELECT oi.product_name, oi.sku, oi.variant_description, oi.quantity,
                oi.unit_price, oi.discount_total, oi.line_total, oi.prescription_id,
                pr.issued_at AS rx_issued_at, pr.prescriber_name AS rx_prescriber,
                od.sphere AS rx_od_sphere, oi_eye.sphere AS rx_oi_sphere
         FROM order_items oi
         LEFT JOIN prescriptions pr ON pr.id = oi.prescription_id
         LEFT JOIN prescription_eyes od ON od.prescription_id = pr.id AND od.eye = 'OD'
         LEFT JOIN prescription_eyes oi_eye ON oi_eye.prescription_id = pr.id AND oi_eye.eye = 'OI'
         WHERE oi.order_id = ?
         ORDER BY oi.product_name ASC, oi.sku ASC"
    );
    $itemsQuery->execute([$order['id']]);
    $items = $itemsQuery->fetchAll();

    $paymentQuery = $pdo->prepare(
        "SELECT status, method, provider_reference, DATE_FORMAT(paid_at, '%Y-%m-%d %H:%i') AS paid_label
         FROM payments
         WHERE order_id = ?
         ORDER BY created_at DESC
         LIMIT 1"
    );
    $paymentQuery->execute([$order['id']]);
    $payment = $paymentQuery->fetch() ?: null;

    $address = null;
    if ($order['shipping_address_id']) {
        $addrQuery = $pdo->prepare(
            "SELECT recipient_name, phone, street, street_extra, city, region, postal_code, country_code
             FROM addresses WHERE id = ? AND user_id = ?"
        );
        $addrQuery->execute([$order['shipping_address_id'], $userId]);
        $address = $addrQuery->fetch() ?: null;
    }

    return [
        'order' => $order,
        'customer_name' => trim($order['first_name'] . ' ' . $order['last_name']),
        'items' => $items,
        'payment' => $payment,
        'address' => $address
    ];
}

function buildOrderInvoicePdf(array $invoice): string
{
    $order = $invoice['order'];
    $items = $invoice['items'];
    $payment = $invoice['payment'];
    $address = $invoice['address'];

    $pdf = new SimplePdf();
    $left = 42.0;
    $right = 553.0;

    // Header band
    $pdf->rect(0, 0, 595.28, 92, [16, 47, 58]);
    $pdf->text($left, 36, 'OPTICA', 20, true, [255, 255, 255]);
    $pdf->text($left, 56, INVOICE_COMPANY['name'] . ' · NIF ' . INVOICE_COMPANY['tax_id'], 9, false, [221, 242, 236]);
    $pdf->text($left, 70, INVOICE_COMPANY['address'] . ' · ' . INVOICE_COMPANY['email'], 8.5, false, [221, 242, 236]);

    $pdf->text($right, 38, 'INVOICE #' . $order['order_number'], 16, true, [255, 255, 255], 'right');
    $pdf->text($right, 56, 'Issued: ' . $order['placed_label'], 9.5, false, [221, 242, 236], 'right');
    $pdf->text($right, 70, 'Status: ' . strtoupper((string)$order['status']), 9.5, true, [255, 121, 93], 'right');

    $y = 118.0;

    // Customer & Delivery columns
    $pdf->text($left, $y, 'BILLED TO', 9, true, [50, 143, 115]);
    $pdf->text(310, $y, 'DELIVERY & PAYMENT', 9, true, [50, 143, 115]);
    $y += 16;

    $pdf->text($left, $y, $invoice['customer_name'], 10.5, true);
    $pdf->text($left, $y + 14, (string)$order['customer_email'], 9.5);

    $deliveryName = SHIPPING_METHODS[$order['delivery_method']]['name'] ?? $order['delivery_method'];
    $pdf->text(310, $y, 'Method: ' . $deliveryName, 9.5, true);

    if ($order['pickup_store_id'] !== null && $order['store_name']) {
        $pdf->text(310, $y + 14, 'Pickup: ' . $order['store_name'], 9.5);
        $pdf->text(310, $y + 27, $order['store_street'] . ', ' . $order['store_city'], 9.0, false, [102, 116, 119]);
    } elseif ($address) {
        $pdf->text($left, $y + 28, $address['recipient_name'], 9.5);
        $pdf->text($left, $y + 41, $address['street'] . ($address['street_extra'] ? ', ' . $address['street_extra'] : ''), 9.0, false, [102, 116, 119]);
        $pdf->text($left, $y + 54, $address['postal_code'] . ' ' . $address['city'], 9.0, false, [102, 116, 119]);
    }

    if ($payment) {
        $payMethod = PAYMENT_METHODS[$payment['method']] ?? ($payment['method'] ?: 'Demo');
        $payText = 'Payment: ' . $payMethod . ' (' . strtoupper($payment['status']) . ')';
        $pdf->text(310, $y + 42, $payText, 9.5);
        if (!empty($payment['provider_reference'])) {
            $pdf->text(310, $y + 55, 'Ref: ' . $payment['provider_reference'], 8.5, false, [102, 116, 119]);
        }
    }

    $y += 82;

    // Table header
    $drawTableHeader = static function (SimplePdf $p, float $topY) use ($left, $right): float {
        $p->rect($left, $topY, $right - $left, 24, [221, 242, 236]);
        $p->text($left + 8, $topY + 15, 'Item', 9.5, true);
        $p->text(345, $topY + 15, 'Qty', 9.5, true, [16, 47, 58], 'right');
        $p->text(420, $topY + 15, 'Unit', 9.5, true, [16, 47, 58], 'right');
        $p->text(485, $topY + 15, 'Disc.', 9.5, true, [16, 47, 58], 'right');
        $p->text($right - 8, $topY + 15, 'Total', 9.5, true, [16, 47, 58], 'right');
        return $topY + 30;
    };

    $pdf->setY($drawTableHeader($pdf, $y));

    foreach ($items as $item) {
        $descParts = [];
        if (!empty($item['variant_description'])) {
            $descParts[] = $item['variant_description'];
        }
        if (!empty($item['sku'])) {
            $descParts[] = 'SKU ' . $item['sku'];
        }
        if (!empty($item['prescription_id']) && !empty($item['rx_issued_at'])) {
            $od = $item['rx_od_sphere'] !== null ? sprintf('%+.2f', (float)$item['rx_od_sphere']) : '—';
            $oi = $item['rx_oi_sphere'] !== null ? sprintf('%+.2f', (float)$item['rx_oi_sphere']) : '—';
            $descParts[] = "Rx {$item['rx_issued_at']} (OD $od / OI $oi)";
        }

        $titleLines = $pdf->wrapText((string)$item['product_name'], 255, 10.0, true);
        $subText = implode(' · ', $descParts);
        $subLines = $subText !== '' ? $pdf->wrapText($subText, 255, 8.5, false) : [];
        $rowHeight = max(24.0, count($titleLines) * 13.0 + count($subLines) * 11.0 + 10.0);

        if ($pdf->getY() + $rowHeight > 740.0) {
            $pdf->addPage();
            $pdf->setY($drawTableHeader($pdf, 48.0));
        }

        $rowY = $pdf->getY();
        $lineY = $rowY + 10;

        foreach ($titleLines as $tl) {
            $pdf->text($left + 8, $lineY, $tl, 10.0, true);
            $lineY += 13;
        }
        foreach ($subLines as $sl) {
            $pdf->text($left + 8, $lineY, $sl, 8.5, false, [102, 116, 119]);
            $lineY += 11;
        }

        $pdf->text(345, $rowY + 10, (string)$item['quantity'], 9.5, false, [16, 47, 58], 'right');
        $pdf->text(420, $rowY + 10, formatMoneyEur((float)$item['unit_price']), 9.5, false, [16, 47, 58], 'right');
        $pdf->text(485, $rowY + 10, (float)$item['discount_total'] > 0 ? '-' . formatMoneyEur((float)$item['discount_total']) : '—', 9.5, false, [16, 47, 58], 'right');
        $pdf->text($right - 8, $rowY + 10, formatMoneyEur((float)$item['line_total']), 9.5, true, [16, 47, 58], 'right');

        $nextY = $rowY + $rowHeight;
        $pdf->line($left, $nextY - 2, $right, $nextY - 2);
        $pdf->setY($nextY + 4);
    }

    $pdf->ensureSpace(120, 60);
    $sumY = $pdf->getY() + 10;

    $pdf->text(360, $sumY, 'Subtotal:', 10);
    $pdf->text($right - 8, $sumY, formatMoneyEur((float)$order['subtotal']), 10, false, [16, 47, 58], 'right');
    $sumY += 16;

    if ((float)$order['discount_total'] > 0) {
        $couponLabel = $order['coupon_code'] ? " ({$order['coupon_code']})" : '';
        $pdf->text(360, $sumY, "Discount{$couponLabel}:", 10, false, [50, 143, 115]);
        $pdf->text($right - 8, $sumY, '-' . formatMoneyEur((float)$order['discount_total']), 10, false, [50, 143, 115], 'right');
        $sumY += 16;
    }

    $pdf->text(360, $sumY, 'Shipping:', 10);
    $pdf->text($right - 8, $sumY, (float)$order['shipping_total'] > 0 ? formatMoneyEur((float)$order['shipping_total']) : 'Free', 10, false, [16, 47, 58], 'right');
    $sumY += 18;

    $pdf->rect(350, $sumY - 12, $right - 350, 28, [247, 248, 243], [16, 47, 58]);
    $pdf->text(360, $sumY + 6, 'GRAND TOTAL:', 11, true);
    $pdf->text($right - 8, $sumY + 6, formatMoneyEur((float)$order['grand_total']), 11, true, [16, 47, 58], 'right');
    $sumY += 28;

    $pdf->text($right - 8, $sumY, 'Includes ' . formatMoneyEur((float)$order['tax_total']) . ' VAT.', 8.5, false, [102, 116, 119], 'right');

    // Footer
    $pdf->line($left, 790, $right, 790);
    $pdf->text($left, 805, 'Thank you for choosing ' . INVOICE_COMPANY['name'] . ' · ' . INVOICE_COMPANY['phone'], 8.5, false, [102, 116, 119]);

    return $pdf->output();
}

function emailOrderInvoice(PDO $pdo, string $userId, int $orderNumber): array
{
    $invoice = loadOrderInvoiceData($pdo, $userId, $orderNumber);
    if (!$invoice) {
        throw new CartException('Order not found.', 404);
    }

    $order = $invoice['order'];
    $pdfBinary = buildOrderInvoicePdf($invoice);
    $filename = "Optica-Invoice-{$orderNumber}.pdf";

    $totalText = formatMoneyEur((float)$order['grand_total']);
    $customerName = $invoice['customer_name'];

    $textBody = "Hello $customerName,\n\n"
        . "Thank you for your order #$orderNumber at Optica.\n"
        . "Order status: {$order['status']}\n"
        . "Total: $totalText\n\n"
        . "Your PDF invoice is attached to this email.\n\n"
        . INVOICE_COMPANY['name'] . "\n" . INVOICE_COMPANY['address'] . "\n";

    $htmlName = htmlspecialchars($customerName, ENT_QUOTES, 'UTF-8');
    $htmlStatus = htmlspecialchars((string)$order['status'], ENT_QUOTES, 'UTF-8');
    $htmlTotal = htmlspecialchars($totalText, ENT_QUOTES, 'UTF-8');

    $htmlBody = "<div style=\"font-family:Arial,sans-serif;color:#102F3A;line-height:1.5\">"
        . "<h2 style=\"color:#102F3A\">Optica &mdash; Order #$orderNumber</h2>"
        . "<p>Hello $htmlName,</p>"
        . "<p>Thank you for your purchase. Your PDF invoice (<strong>$filename</strong>) is attached to this email.</p>"
        . "<p><strong>Status:</strong> $htmlStatus<br><strong>Total:</strong> $htmlTotal</p>"
        . "<p style=\"font-size:12px;color:#667477\">" . htmlspecialchars(INVOICE_COMPANY['name'], ENT_QUOTES, 'UTF-8') . "</p>"
        . "</div>";

    return sendOpticaEmail(
        (string)$order['customer_email'],
        $customerName,
        "Optica Invoice - Order #$orderNumber",
        $textBody,
        $htmlBody,
        [
            [
                'filename' => $filename,
                'mime_type' => 'application/pdf',
                'content' => $pdfBinary
            ]
        ]
    );
}
