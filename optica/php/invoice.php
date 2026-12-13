<?php

/*
|--------------------------------------------------------------------------
| Invoice PDF Download & Email API (logged-in customers, own orders only)
|--------------------------------------------------------------------------
| GET  php/invoice.php?number=1001[&download=1] -> streams PDF invoice
| POST php/invoice.php (JSON) {action: 'email_invoice', order_number}
|      -> generates PDF invoice and emails it as an attachment
|--------------------------------------------------------------------------
*/

session_start();

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/invoice_lib.php';

function respondJson(array $data, int $status = 200): void
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $userId = sessionUserId($pdo);

    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        if (!$userId) {
            http_response_code(401);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Please log in to download your invoice.';
            exit;
        }

        $number = $_GET['number'] ?? '';
        if (!is_string($number) || !ctype_digit($number) || strlen($number) > 18) {
            http_response_code(422);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Invalid order number.';
            exit;
        }

        $invoice = loadOrderInvoiceData($pdo, $userId, (int)$number);
        if (!$invoice) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Order not found.';
            exit;
        }

        $pdf = buildOrderInvoicePdf($invoice);
        $disposition = !empty($_GET['download']) ? 'attachment' : 'inline';
        $filename = "Optica-Invoice-$number.pdf";

        header('Content-Type: application/pdf');
        header("Content-Disposition: $disposition; filename=\"$filename\"");
        header('Content-Length: ' . strlen($pdf));
        header('Cache-Control: private, no-store');
        echo $pdf;
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        respondJson(['success' => false, 'message' => 'Method not allowed.'], 405);
    }

    if (!$userId) {
        throw new CartException('Please log in to email your invoice.', 401);
    }

    if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) {
        respondJson(['success' => false, 'message' => 'Unsupported content type.'], 415);
    }

    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input) || ($input['action'] ?? '') !== 'email_invoice') {
        throw new CartException('Invalid request.', 400);
    }

    $number = $input['order_number'] ?? null;
    if (is_int($number)) {
        $number = (string)$number;
    }
    if (!is_string($number) || !ctype_digit($number) || strlen($number) > 18) {
        throw new CartException('Invalid order number.');
    }

    $result = emailOrderInvoice($pdo, $userId, (int)$number);
    if (!$result['sent']) {
        throw new CartException($result['error'] ?: 'Could not send invoice email.', 500);
    }

    $msg = $result['transport'] === 'smtp' || $result['transport'] === 'mail'
        ? 'Invoice PDF emailed to your order email address.'
        : 'Invoice email with PDF attachment was saved to the local outbox (' . ($result['outbox_file'] ?? '') . ').';

    respondJson([
        'success' => true,
        'message' => $msg,
        'transport' => $result['transport'],
        'outbox_file' => $result['outbox_file']
    ]);
} catch (CartException $e) {
    respondJson(['success' => false, 'message' => $e->getMessage()], $e->status);
} catch (Throwable $e) {
    error_log($e->getMessage());
    respondJson(['success' => false, 'message' => 'Unable to process invoice right now.'], 500);
}
