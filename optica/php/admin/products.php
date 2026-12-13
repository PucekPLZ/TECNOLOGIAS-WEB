
<?php

require_once __DIR__ . '/../session.php';

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../database.php';

// Verify admin access
if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode([
        'success' => false,
        'message' => 'Not logged in.'
    ]);
    exit;
}

$accessQuery = $pdo->prepare(
    "SELECT roles.code
     FROM users
     INNER JOIN roles ON users.role_id = roles.id
     WHERE users.id = ?
     AND users.status = 'active'"
);

$accessQuery->execute([$_SESSION['user_id']]);
$user = $accessQuery->fetch();

if (!$user || $user['code'] !== 'admin') {
    http_response_code(403);
    echo json_encode([
        'success' => false,
        'message' => 'Access denied.'
    ]);
    exit;
}

// Generate UUID
function generateUUID(): string
{
    $data = random_bytes(16);

    $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
    $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);

    return vsprintf(
        '%s%s-%s-%s-%s-%s%s%s',
        str_split(bin2hex($data), 4)
    );
}

// Generate product slug
function generateSlug(string $name): string
{
    $name = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name);
    $name = strtolower($name);
    $name = preg_replace('/[^a-z0-9]+/', '-', $name);
    $name = trim($name, '-');

    return $name ?: 'product';
}

// Validate product form data
function validateProductInput(): array
{
    $name = trim($_POST['name'] ?? '');
    $categoryId = filter_var(
        $_POST['category_id'] ?? '',
        FILTER_VALIDATE_INT
    );

    $brandId = trim($_POST['brand_id'] ?? '');
    $productType = trim($_POST['product_type'] ?? '');
    $status = trim($_POST['status'] ?? 'draft');
    $shortDescription = trim($_POST['short_description'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $sku = trim($_POST['sku'] ?? '');
    $price = $_POST['price'] ?? '';

    $requiresPrescription = isset($_POST['requires_prescription']) ? 1 : 0;

    $allowedTypes = [
        'eyeglasses',
        'sunglasses',
        'contact_lenses',
        'lenses',
        'accessory',
        'other'
    ];

    $allowedStatuses = [
        'draft',
        'active',
        'inactive',
        'discontinued'
    ];

    if ($name === '' || strlen($name) > 180) {
        throw new InvalidArgumentException(
            'Please enter a valid product name.'
        );
    }

    if (!$categoryId) {
        throw new InvalidArgumentException(
            'Please select a category.'
        );
    }

    if (!in_array($productType, $allowedTypes, true)) {
        throw new InvalidArgumentException(
            'Please select a valid product type.'
        );
    }

    if (!in_array($status, $allowedStatuses, true)) {
        throw new InvalidArgumentException(
            'Please select a valid status.'
        );
    }

    if ($sku === '' || strlen($sku) > 80) {
        throw new InvalidArgumentException(
            'Please enter a valid SKU.'
        );
    }

    if (
        !is_numeric($price) ||
        !is_finite((float)$price) ||
        (float)$price < 0 || !preg_match('/^\d{1,8}(\.\d{1,2})?$/D', (string)$price)
    ) {
        throw new InvalidArgumentException(
            'Enter a non-negative price with up to two decimal places.'
        );
    }

    if (strlen($shortDescription) > 300) {
        throw new InvalidArgumentException(
            'The short description is too long.'
        );
    }

    if (
        $brandId !== '' &&
        !filter_var($brandId, FILTER_VALIDATE_INT)
    ) {
        throw new InvalidArgumentException(
            'Please select a valid brand.'
        );
    }

    return [
        'name' => $name,
        'category_id' => $categoryId,
        'brand_id' => $brandId !== '' ? $brandId : null,
        'product_type' => $productType,
        'status' => $status,
        'short_description' => $shortDescription !== ''
            ? $shortDescription
            : null,
        'description' => $description !== ''
            ? $description
            : null,
        'sku' => $sku,
        'price' => number_format((float)$price, 2, '.', ''),
        'requires_prescription' => $requiresPrescription
    ];
}

// Validate category and brand references
function validateReferences(PDO $pdo, array $data): void
{
    $categoryCheck = $pdo->prepare(
        "SELECT id
         FROM categories
         WHERE id = ?
         AND active = 1"
    );

    $categoryCheck->execute([$data['category_id']]);

    if (!$categoryCheck->fetch()) {
        throw new InvalidArgumentException(
            'The selected category is not available.'
        );
    }

    if ($data['brand_id'] !== null) {
        $brandCheck = $pdo->prepare(
            "SELECT id
             FROM brands
             WHERE id = ?"
        );

        $brandCheck->execute([$data['brand_id']]);

        if (!$brandCheck->fetch()) {
            throw new InvalidArgumentException(
                'The selected brand does not exist.'
            );
        }
    }
}

try {

    /*
    |--------------------------------------------------------------------------
    | LOAD FORM OPTIONS
    |--------------------------------------------------------------------------
    */

    if (
        $_SERVER['REQUEST_METHOD'] === 'GET' &&
        ($_GET['action'] ?? '') === 'options'
    ) {

        $categoryQuery = $pdo->query(
            "SELECT id, name
             FROM categories
             WHERE active = 1
             ORDER BY sort_order ASC, name ASC"
        );

        $brandQuery = $pdo->query(
            "SELECT id, name
             FROM brands
             ORDER BY name ASC"
        );

        echo json_encode([
            'success' => true,
            'categories' => $categoryQuery->fetchAll(PDO::FETCH_ASSOC),
            'brands' => $brandQuery->fetchAll(PDO::FETCH_ASSOC)
        ]);

        exit;
    }

    /*
    |--------------------------------------------------------------------------
    | LOAD SINGLE PRODUCT FOR EDITING
    |--------------------------------------------------------------------------
    */

    if (
        $_SERVER['REQUEST_METHOD'] === 'GET' &&
        ($_GET['action'] ?? '') === 'single'
    ) {

        $productId = trim($_GET['id'] ?? '');

        if ($productId === '') {
            throw new InvalidArgumentException(
                'Missing product ID.'
            );
        }

        $query = $pdo->prepare(
            "SELECT
                p.id,
                p.category_id,
                p.brand_id,
                p.name,
                p.product_type,
                p.status,
                p.short_description,
                p.description,
                p.requires_prescription,
                v.sku,
                v.price
             FROM products p
             LEFT JOIN product_variants v
                ON v.product_id = p.id
             WHERE p.id = ?
             ORDER BY v.created_at ASC
             LIMIT 1"
        );

        $query->execute([$productId]);

        $product = $query->fetch(PDO::FETCH_ASSOC);

        if (!$product) {
            http_response_code(404);

            echo json_encode([
                'success' => false,
                'message' => 'Product not found.'
            ]);

            exit;
        }

        echo json_encode([
            'success' => true,
            'product' => $product
        ]);

        exit;
    }

    /*
    |--------------------------------------------------------------------------
    | CREATE, UPDATE OR DELETE PRODUCT
    |--------------------------------------------------------------------------
    */

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {

        if (($_SERVER['HTTP_X_OPTICA_REQUEST'] ?? '') !== 'products') {
            http_response_code(403);
            exit(json_encode(['success'=>false,'message'=>'Reload the products page before saving.']));
        }
        $action = $_POST['action'] ?? 'create';

        /*
        |--------------------------------------------------------------------------
        | DELETE PRODUCT
        |--------------------------------------------------------------------------
        */

        if ($action === 'delete') {

            $productId = trim($_POST['product_id'] ?? '');

            if ($productId === '') {
                throw new InvalidArgumentException(
                    'Missing product ID.'
                );
            }

            $pdo->beginTransaction();

            // Verify and lock product
            $productCheck = $pdo->prepare(
                "SELECT id
                 FROM products
                 WHERE id = ?
                 FOR UPDATE"
            );

            $productCheck->execute([$productId]);

            if (!$productCheck->fetch()) {
                throw new InvalidArgumentException(
                    'Product not found.'
                );
            }

            // Get product variants
            $variantQuery = $pdo->prepare(
                "SELECT id
                 FROM product_variants
                 WHERE product_id = ?"
            );

            $variantQuery->execute([$productId]);

            $variants = $variantQuery->fetchAll(PDO::FETCH_COLUMN);

            // Protect products referenced by other records
            if (!empty($variants)) {

                $placeholders = implode(
                    ',',
                    array_fill(0, count($variants), '?')
                );

                $protectedTables = [
                    'cart_items' => 'This product is currently used in a shopping cart.',
                    'order_items' => 'This product is linked to an order and cannot be deleted.',
                    'inventory' => 'This product has inventory records and cannot be deleted.',
                    'purchase_order_items' => 'This product is linked to a purchase order.'
                ];

                foreach ($protectedTables as $table => $message) {

                    $check = $pdo->prepare(
                        "SELECT COUNT(*)
                         FROM `$table`
                         WHERE variant_id IN ($placeholders)"
                    );

                    $check->execute($variants);

                    if ((int)$check->fetchColumn() > 0) {
                        throw new InvalidArgumentException($message);
                    }
                }

                // Protect products with customer reviews
                $reviewCheck = $pdo->prepare(
                    "SELECT COUNT(*)
                     FROM reviews
                     WHERE product_id = ?"
                );

                $reviewCheck->execute([$productId]);

                if ((int)$reviewCheck->fetchColumn() > 0) {
                    throw new InvalidArgumentException(
                        'This product has customer reviews and cannot be deleted.'
                    );
                }
            }

            // Delete product images
            $imageDelete = $pdo->prepare(
                "DELETE FROM product_images
                 WHERE product_id = ?"
            );

            $imageDelete->execute([$productId]);

            // Delete product variants
            $variantDelete = $pdo->prepare(
                "DELETE FROM product_variants
                 WHERE product_id = ?"
            );

            $variantDelete->execute([$productId]);

            // Delete product
            $productDelete = $pdo->prepare(
                "DELETE FROM products
                 WHERE id = ?"
            );

            $productDelete->execute([$productId]);

            $pdo->commit();

            echo json_encode([
                'success' => true,
                'message' => 'Product deleted successfully.'
            ]);

            exit;
        }

        /*
        |--------------------------------------------------------------------------
        | CREATE OR UPDATE PRODUCT
        |--------------------------------------------------------------------------
        */

        $data = validateProductInput();

        validateReferences($pdo, $data);

        /*
        |--------------------------------------------------------------------------
        | UPDATE PRODUCT
        |--------------------------------------------------------------------------
        */

        if ($action === 'update') {

            $productId = trim($_POST['product_id'] ?? '');

            if ($productId === '') {
                throw new InvalidArgumentException(
                    'Missing product ID.'
                );
            }

            $pdo->beginTransaction();

            // Verify product
            $productCheck = $pdo->prepare(
                "SELECT id
                 FROM products
                 WHERE id = ?
                 FOR UPDATE"
            );

            $productCheck->execute([$productId]);

            if (!$productCheck->fetch()) {
                throw new InvalidArgumentException(
                    'Product not found.'
                );
            }

            // Update product details
            $updateProduct = $pdo->prepare(
                "UPDATE products SET
                    category_id = ?,
                    brand_id = ?,
                    name = ?,
                    short_description = ?,
                    description = ?,
                    product_type = ?,
                    status = ?,
                    requires_prescription = ?
                 WHERE id = ?"
            );

            $updateProduct->execute([
                $data['category_id'],
                $data['brand_id'],
                $data['name'],
                $data['short_description'],
                $data['description'],
                $data['product_type'],
                $data['status'],
                $data['requires_prescription'],
                $productId
            ]);

            // Find first existing variant
            $variantCheck = $pdo->prepare(
                "SELECT id
                 FROM product_variants
                 WHERE product_id = ?
                 ORDER BY created_at ASC
                 LIMIT 1
                 FOR UPDATE"
            );

            $variantCheck->execute([$productId]);

            $variant = $variantCheck->fetch(PDO::FETCH_ASSOC);

            if ($variant) {

                // Check SKU uniqueness
                $skuCheck = $pdo->prepare(
                    "SELECT id
                     FROM product_variants
                     WHERE sku = ?
                     AND id != ?"
                );

                $skuCheck->execute([
                    $data['sku'],
                    $variant['id']
                ]);

                if ($skuCheck->fetch()) {
                    throw new InvalidArgumentException(
                        'This SKU is already in use.'
                    );
                }

                // Update variant
                $updateVariant = $pdo->prepare(
                    "UPDATE product_variants
                     SET sku = ?,
                         price = ?
                     WHERE id = ?"
                );

                $updateVariant->execute([
                    $data['sku'],
                    $data['price'],
                    $variant['id']
                ]);

            } else {

                // Create variant if product has none
                $insertVariant = $pdo->prepare(
                    "INSERT INTO product_variants (
                        id,
                        product_id,
                        sku,
                        variant_name,
                        price,
                        active
                    ) VALUES (?, ?, ?, 'Default', ?, 1)"
                );

                $insertVariant->execute([
                    generateUUID(),
                    $productId,
                    $data['sku'],
                    $data['price']
                ]);
            }

            $pdo->commit();

            echo json_encode([
                'success' => true,
                'message' => 'Product updated successfully.'
            ]);

            exit;
        }

        /*
        |--------------------------------------------------------------------------
        | CREATE PRODUCT
        |--------------------------------------------------------------------------
        */

        if ($action === 'create') {

            // Generate unique slug
            $baseSlug = generateSlug($data['name']);

            $slug = $baseSlug;
            $counter = 1;

            $slugCheck = $pdo->prepare(
                "SELECT id
                 FROM products
                 WHERE slug = ?"
            );

            while (true) {

                $slugCheck->execute([$slug]);

                if (!$slugCheck->fetch()) {
                    break;
                }

                $counter++;
                $slug = $baseSlug . '-' . $counter;
            }

            $pdo->beginTransaction();

            $productId = generateUUID();
            $variantId = generateUUID();

            // Insert product
            $productQuery = $pdo->prepare(
                "INSERT INTO products (
                    id,
                    category_id,
                    brand_id,
                    name,
                    slug,
                    short_description,
                    description,
                    product_type,
                    status,
                    requires_prescription
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );

            $productQuery->execute([
                $productId,
                $data['category_id'],
                $data['brand_id'],
                $data['name'],
                $slug,
                $data['short_description'],
                $data['description'],
                $data['product_type'],
                $data['status'],
                $data['requires_prescription']
            ]);

            // Insert first product variant
            $variantQuery = $pdo->prepare(
                "INSERT INTO product_variants (
                    id,
                    product_id,
                    sku,
                    variant_name,
                    price,
                    active
                ) VALUES (?, ?, ?, 'Default', ?, 1)"
            );

            $variantQuery->execute([
                $variantId,
                $productId,
                $data['sku'],
                $data['price']
            ]);

            $pdo->commit();

            echo json_encode([
                'success' => true,
                'message' => 'Product created successfully.'
            ]);

            exit;
        }

        throw new InvalidArgumentException(
            'Invalid product action.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | LOAD PRODUCT LIST
    |--------------------------------------------------------------------------
    */

    if ($_SERVER['REQUEST_METHOD'] === 'GET') {

        $search = trim($_GET['search'] ?? '');
        $status = trim($_GET['status'] ?? '');

        $sql = "
            SELECT
                p.id,
                p.name,
                p.product_type,
                p.status,
                c.name AS category_name,
                b.name AS brand_name,
                MIN(v.price) AS price
            FROM products p
            LEFT JOIN categories c
                ON p.category_id = c.id
            LEFT JOIN brands b
                ON p.brand_id = b.id
            LEFT JOIN product_variants v
                ON p.id = v.product_id
            WHERE 1 = 1
        ";

        $params = [];

        if ($search !== '') {
            $sql .= " AND p.name LIKE ?";
            $params[] = "%$search%";
        }

        if ($status !== '') {
            $sql .= " AND p.status = ?";
            $params[] = $status;
        }

        $sql .= "
            GROUP BY
                p.id,
                p.name,
                p.product_type,
                p.status,
                c.name,
                b.name
            ORDER BY p.created_at DESC
        ";

        $query = $pdo->prepare($sql);
        $query->execute($params);

        echo json_encode([
            'success' => true,
            'products' => $query->fetchAll(PDO::FETCH_ASSOC)
        ]);

        exit;
    }

    // Unsupported request method
    http_response_code(405);

    echo json_encode([
        'success' => false,
        'message' => 'Method not allowed.'
    ]);

} catch (InvalidArgumentException $e) {

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    http_response_code(422);

    echo json_encode([
        'success' => false,
        'message' => $e->getMessage()
    ]);

} catch (PDOException $e) {

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log($e->getMessage());

    if ($e->getCode() === '23000') {
        http_response_code(409);

        echo json_encode([
            'success' => false,
            'message' => 'This SKU or product identifier already exists, or the product is referenced by another record.'
        ]);

    } else {
        http_response_code(500);

        echo json_encode([
            'success' => false,
            'message' => 'A database error occurred while processing the product.'
        ]);
    }

} catch (Throwable $e) {

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log($e->getMessage());

    http_response_code(500);

    echo json_encode([
        'success' => false,
        'message' => 'An unexpected error occurred.'
    ]);
}

?>