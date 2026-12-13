<?php

/*
|--------------------------------------------------------------------------
| Product Reviews API
|--------------------------------------------------------------------------
| GET  php/reviews.php?product_id=<uuid>
|        -> approved reviews, rating summary, and current buyer eligibility
| POST php/reviews.php (JSON body, logged-in buyers)
|        -> {action: 'save', product_id, rating, title, body}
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

function cleanProductUuid($value): string
{
    if (!is_string($value) || !preg_match('/^[0-9a-f-]{36}$/', $value)) {
        throw new CartException('Invalid product.');
    }
    return $value;
}

function loadProductReviewsPayload(PDO $pdo, string $productId, ?string $userId): array
{
    $listQuery = $pdo->prepare(
        "SELECT r.id, r.rating, r.title, r.body, r.approved, r.order_item_id,
                DATE_FORMAT(r.created_at, '%Y-%m-%d') AS created_on,
                u.first_name, u.last_name,
                (r.customer_id = ?) AS is_mine
         FROM reviews r
         JOIN users u ON u.id = r.customer_id
         WHERE r.product_id = ?
           AND (r.approved = 1 OR r.customer_id = ?)
         ORDER BY r.created_at DESC"
    );
    $listQuery->execute([$userId ?? '', $productId, $userId ?? '']);

    $reviews = [];
    $myReview = null;
    $sum = 0;
    $approvedCount = 0;

    foreach ($listQuery->fetchAll() as $row) {
        $initial = $row['last_name'] !== '' ? strtoupper(substr($row['last_name'], 0, 1)) . '.' : '';
        $entry = [
            'id' => $row['id'],
            'author' => trim($row['first_name'] . ' ' . $initial),
            'rating' => (int)$row['rating'],
            'title' => $row['title'],
            'body' => $row['body'],
            'approved' => (bool)$row['approved'],
            'verified_purchase' => $row['order_item_id'] !== null,
            'created_on' => $row['created_on'],
            'is_mine' => (bool)$row['is_mine']
        ];

        if ($entry['approved']) {
            $sum += $entry['rating'];
            $approvedCount++;
            $reviews[] = $entry;
        }

        if ($entry['is_mine']) {
            $myReview = $entry;
        }
    }

    return [
        'enabled' => REVIEWS_ENABLED,
        'reviews' => $reviews,
        'rating_avg' => $approvedCount > 0 ? round($sum / $approvedCount, 1) : null,
        'review_count' => $approvedCount,
        'logged_in' => $userId !== null,
        'my_review' => $myReview
    ];
}

try {
    if (!REVIEWS_ENABLED) {
        respond(['success' => true, 'enabled' => false, 'reviews' => [], 'rating_avg' => null, 'review_count' => 0]);
    }

    $method = $_SERVER['REQUEST_METHOD'];
    $userId = sessionUserId($pdo);

    if ($method === 'GET') {
        $productId = cleanProductUuid($_GET['product_id'] ?? null);
        respond(['success' => true] + loadProductReviewsPayload($pdo, $productId, $userId));
    }

    if ($method !== 'POST') {
        respond(['success' => false, 'message' => 'Method not allowed.'], 405);
    }

    if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) {
        respond(['success' => false, 'message' => 'Unsupported content type.'], 415);
    }

    if (!$userId) {
        throw new CartException('Please log in to write a review.', 401);
    }

    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input) || ($input['action'] ?? '') !== 'save') {
        throw new CartException('Invalid request.', 400);
    }

    $productId = cleanProductUuid($input['product_id'] ?? null);

    $productCheck = $pdo->prepare("SELECT id FROM products WHERE id = ? AND status = 'active'");
    $productCheck->execute([$productId]);
    if (!$productCheck->fetchColumn()) {
        throw new CartException('Product not found.', 404);
    }

    $rating = filter_var($input['rating'] ?? null, FILTER_VALIDATE_INT);
    if (!$rating || $rating < 1 || $rating > 5) {
        throw new CartException('Please choose a rating between 1 and 5 stars.');
    }

    $title = cleanText($input['title'] ?? '', 'Review title', 2, 120, false);
    $body = cleanText($input['body'] ?? '', 'Review comment', 5, 1500, true);

    // Check if this buyer has purchased the product (for verified purchase badge)
    $purchaseQuery = $pdo->prepare(
        "SELECT oi.id
         FROM order_items oi
         JOIN orders o ON o.id = oi.order_id
         JOIN product_variants v ON v.id = oi.variant_id
         WHERE o.customer_id = ?
           AND v.product_id = ?
           AND o.status IN ('confirmed', 'processing', 'ready', 'shipped', 'delivered')
         ORDER BY o.placed_at DESC
         LIMIT 1"
    );
    $purchaseQuery->execute([$userId, $productId]);
    $orderItemId = $purchaseQuery->fetchColumn() ?: null;

    $approved = REVIEW_AUTO_APPROVE ? 1 : 0;

    $existing = $pdo->prepare("SELECT id FROM reviews WHERE product_id = ? AND customer_id = ?");
    $existing->execute([$productId, $userId]);
    $existingId = $existing->fetchColumn();

    if ($existingId) {
        $pdo->prepare(
            "UPDATE reviews
             SET rating = ?, title = ?, body = ?, order_item_id = COALESCE(order_item_id, ?), approved = ?
             WHERE id = ?"
        )->execute([$rating, $title, $body, $orderItemId, $approved, $existingId]);
        $msg = 'Your review has been updated.';
    } else {
        $pdo->prepare(
            "INSERT INTO reviews (id, product_id, customer_id, order_item_id, rating, title, body, approved)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
        )->execute([newUuid(), $productId, $userId, $orderItemId, $rating, $title, $body, $approved]);
        $msg = $approved ? 'Thank you! Your review has been published.' : 'Thank you! Your review has been submitted for approval.';
    }

    respond(['success' => true, 'message' => $msg] + loadProductReviewsPayload($pdo, $productId, $userId));
} catch (CartException $e) {
    respond(['success' => false, 'message' => $e->getMessage()], $e->status);
} catch (Throwable $e) {
    error_log($e->getMessage());
    respond(['success' => false, 'message' => 'Unable to process reviews right now.'], 500);
}
