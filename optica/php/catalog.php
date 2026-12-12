<?php

/*
|--------------------------------------------------------------------------
| Public catalog API (read-only)
|--------------------------------------------------------------------------
| GET php/catalog.php?action=home
| GET php/catalog.php?action=filters
| GET php/catalog.php?action=list&q=&category=&brand=&type=&min_price=
|        &max_price=&in_stock=1&offers=1&sort=&page=&per_page=
| GET php/catalog.php?action=product&slug=...
|--------------------------------------------------------------------------
*/

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/checkout_lib.php';   // only for releaseExpiredOrdersQuietly()

const PRODUCT_TYPES = [
    'eyeglasses', 'sunglasses', 'contact_lenses',
    'lenses', 'accessory', 'other'
];

const SORT_OPTIONS = [
    'newest'     => 'p.created_at DESC, p.name ASC',
    'price_asc'  => 'agg.min_price ASC, p.name ASC',
    'price_desc' => 'agg.min_price DESC, p.name ASC',
    'name_asc'   => 'p.name ASC',
    'name_desc'  => 'p.name DESC',
    'discount'   => 'agg.max_discount_pct DESC, p.name ASC'
];

function respond(array $data, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

/*
 * FROM/JOIN block shared by every product query.
 * "agg" summarises the ACTIVE variants of each product:
 * price range, discount, and stock summed across all stores.
 */
const PRODUCT_FROM = "
    FROM products p
    JOIN categories c ON c.id = p.category_id AND c.active = 1
    LEFT JOIN brands b ON b.id = p.brand_id
    JOIN (
        SELECT
            v.product_id,
            COUNT(*) AS variant_count,
            MIN(v.price) AS min_price,
            MAX(v.price) AS max_price,
            MAX(CASE WHEN v.compare_at_price > v.price
                     THEN ROUND((1 - v.price / v.compare_at_price) * 100)
                END) AS max_discount_pct,
            MIN(CASE WHEN v.compare_at_price > v.price
                     THEN v.compare_at_price
                END) AS compare_at_min,
            COALESCE(SUM(st.available), 0) AS available
        FROM product_variants v
        LEFT JOIN (
            SELECT variant_id,
                   SUM(GREATEST(quantity - reserved_quantity, 0)) AS available
            FROM inventory
            GROUP BY variant_id
        ) st ON st.variant_id = v.id
        WHERE v.active = 1
        GROUP BY v.product_id
    ) agg ON agg.product_id = p.id
";

const PRODUCT_COLUMNS = "
    p.id, p.name, p.slug, p.short_description, p.product_type,
    p.requires_prescription, p.featured, p.created_at,
    c.name AS category_name, c.slug AS category_slug,
    b.name AS brand_name, b.slug AS brand_slug,
    agg.variant_count, agg.min_price, agg.max_price,
    agg.max_discount_pct, agg.compare_at_min, agg.available,
    (SELECT i.image_url FROM product_images i
      WHERE i.product_id = p.id AND i.variant_id IS NULL
      ORDER BY i.is_primary DESC, i.sort_order ASC LIMIT 1) AS image_url,
    (SELECT i.alt_text FROM product_images i
      WHERE i.product_id = p.id AND i.variant_id IS NULL
      ORDER BY i.is_primary DESC, i.sort_order ASC LIMIT 1) AS image_alt,
    (SELECT ROUND(AVG(r.rating), 1) FROM reviews r
      WHERE r.product_id = p.id AND r.approved = 1) AS rating_avg,
    (SELECT COUNT(*) FROM reviews r
      WHERE r.product_id = p.id AND r.approved = 1) AS review_count
";

function formatProduct(array $r): array
{
    $available = (int)$r['available'];

    return [
        'id' => $r['id'],
        'name' => $r['name'],
        'slug' => $r['slug'],
        'short_description' => $r['short_description'],
        'product_type' => $r['product_type'],
        'category' => ['name' => $r['category_name'], 'slug' => $r['category_slug']],
        'brand' => $r['brand_name']
            ? ['name' => $r['brand_name'], 'slug' => $r['brand_slug']]
            : null,
        'requires_prescription' => (bool)$r['requires_prescription'],
        'featured' => (bool)$r['featured'],
        'min_price' => (float)$r['min_price'],
        'max_price' => (float)$r['max_price'],
        'compare_at_price' => $r['compare_at_min'] !== null ? (float)$r['compare_at_min'] : null,
        'discount_pct' => $r['max_discount_pct'] !== null ? (int)$r['max_discount_pct'] : null,
        'variant_count' => (int)$r['variant_count'],
        'in_stock' => $available > 0,
        'image' => $r['image_url'],
        'image_alt' => $r['image_alt'] ?: $r['name'],
        'rating_avg' => $r['rating_avg'] !== null ? (float)$r['rating_avg'] : null,
        'review_count' => (int)$r['review_count']
    ];
}

function fetchProducts(PDO $pdo, string $where, array $params, string $order, int $limit, int $offset = 0): array
{
    $sql = "SELECT " . PRODUCT_COLUMNS . PRODUCT_FROM
         . " WHERE p.status = 'active' $where"
         . " ORDER BY $order LIMIT " . (int)$limit . " OFFSET " . (int)$offset;

    $query = $pdo->prepare($sql);
    $query->execute($params);

    return array_map('formatProduct', $query->fetchAll());
}

/* Escape LIKE wildcards typed by the visitor. */
function likeValue(string $text): string
{
    return '%' . addcslashes($text, '%_\\') . '%';
}

/* Comma-separated list of slugs -> clean array. */
function slugList(string $raw): array
{
    $items = array_filter(array_map('trim', explode(',', $raw)), static function ($s) {
        return $s !== '' && preg_match('/^[a-z0-9-]{1,200}$/', $s);
    });

    return array_slice(array_values(array_unique($items)), 0, 20);
}

try {

    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        respond(['success' => false, 'message' => 'Method not allowed.'], 405);
    }

    $action = $_GET['action'] ?? 'list';

    // Stock held by orders nobody paid in time is given back, so it shows as available
    releaseExpiredOrdersQuietly($pdo);

    /*
    |----------------------------------------------------------------------
    | BRANDS: every brand that has products on sale (brands page)
    |----------------------------------------------------------------------
    */
    if ($action === 'brands') {

        $brands = $pdo->query(
            "SELECT b.name, b.slug, b.description, b.website,
                    COUNT(DISTINCT p.id) AS product_count
             FROM brands b
             JOIN products p ON p.brand_id = b.id AND p.status = 'active'
             WHERE EXISTS (SELECT 1 FROM product_variants v WHERE v.product_id = p.id AND v.active = 1)
             GROUP BY b.id, b.name, b.slug, b.description, b.website
             ORDER BY b.name ASC"
        )->fetchAll();

        foreach ($brands as &$brand) {
            $brand['product_count'] = (int)$brand['product_count'];
        }
        unset($brand);

        respond(['success' => true, 'brands' => $brands]);
    }

    /*
    |----------------------------------------------------------------------
    | STORES: our open stores (locations page)
    |----------------------------------------------------------------------
    */
    if ($action === 'stores') {

        respond([
            'success' => true,
            'stores' => $pdo->query(
                "SELECT name, phone, email, street, city, postal_code
                 FROM stores WHERE active = 1 ORDER BY city ASC, name ASC"
            )->fetchAll()
        ]);
    }

    /*
    |----------------------------------------------------------------------
    | HOME: featured products, offers and categories
    |----------------------------------------------------------------------
    */
    if ($action === 'home') {

        $categories = $pdo->query(
            "SELECT id, name, slug FROM categories
             WHERE active = 1 AND parent_id IS NULL
             ORDER BY sort_order ASC, name ASC"
        )->fetchAll();

        respond([
            'success' => true,
            'categories' => $categories,
            'featured' => fetchProducts($pdo, 'AND p.featured = 1', [], SORT_OPTIONS['newest'], 8),
            'offers' => fetchProducts($pdo, 'AND agg.max_discount_pct IS NOT NULL', [], SORT_OPTIONS['discount'], 8)
        ]);
    }

    /*
    |----------------------------------------------------------------------
    | FILTERS: options for the catalog sidebar
    |----------------------------------------------------------------------
    */
    if ($action === 'filters') {

        $categories = $pdo->query(
            "SELECT c.name, c.slug, COUNT(DISTINCT p.id) AS product_count
             FROM categories c
             LEFT JOIN products p ON p.category_id = c.id AND p.status = 'active'
                  AND EXISTS (SELECT 1 FROM product_variants v WHERE v.product_id = p.id AND v.active = 1)
             WHERE c.active = 1
             GROUP BY c.id, c.name, c.slug, c.sort_order
             ORDER BY c.sort_order ASC, c.name ASC"
        )->fetchAll();

        $brands = $pdo->query(
            "SELECT b.name, b.slug, COUNT(DISTINCT p.id) AS product_count
             FROM brands b
             JOIN products p ON p.brand_id = b.id AND p.status = 'active'
                  AND EXISTS (SELECT 1 FROM product_variants v WHERE v.product_id = p.id AND v.active = 1)
             GROUP BY b.id, b.name, b.slug
             ORDER BY b.name ASC"
        )->fetchAll();

        $types = $pdo->query(
            "SELECT p.product_type AS value, COUNT(*) AS product_count
             FROM products p
             WHERE p.status = 'active'
               AND EXISTS (SELECT 1 FROM product_variants v WHERE v.product_id = p.id AND v.active = 1)
             GROUP BY p.product_type
             ORDER BY p.product_type ASC"
        )->fetchAll();

        $range = $pdo->query(
            "SELECT MIN(v.price) AS min_price, MAX(v.price) AS max_price
             FROM product_variants v
             JOIN products p ON p.id = v.product_id AND p.status = 'active'
             WHERE v.active = 1"
        )->fetch();

        respond([
            'success' => true,
            'categories' => $categories,
            'brands' => $brands,
            'types' => $types,
            'price_range' => [
                'min' => (float)($range['min_price'] ?? 0),
                'max' => (float)($range['max_price'] ?? 0)
            ],
            'sort_options' => array_keys(SORT_OPTIONS)
        ]);
    }

    /*
    |----------------------------------------------------------------------
    | LIST: search, filters, sorting and pagination
    |----------------------------------------------------------------------
    */
    if ($action === 'list') {

        $where = '';
        $params = [];

        // Free-text search: every word must match name, description, brand or category
        $search = trim((string)($_GET['q'] ?? ''));

        // Must be valid UTF-8 and reasonably short (no mbstring needed)
        if (!preg_match('//u', $search) || strlen($search) > 200) {
            respond(['success' => false, 'message' => 'Invalid search text.'], 422);
        }

        if ($search !== '') {
            $words = array_slice(preg_split('/\s+/u', $search), 0, 5);

            foreach ($words as $word) {
                $where .= " AND (p.name LIKE ? OR p.short_description LIKE ?
                                 OR b.name LIKE ? OR c.name LIKE ?)";
                $like = likeValue($word);
                array_push($params, $like, $like, $like, $like);
            }
        }

        // Category (a parent category also includes its children)
        $categories = slugList((string)($_GET['category'] ?? ''));

        if ($categories) {
            $in = implode(',', array_fill(0, count($categories), '?'));
            $where .= " AND (c.slug IN ($in)
                        OR c.parent_id IN (SELECT id FROM categories WHERE slug IN ($in)))";
            $params = array_merge($params, $categories, $categories);
        }

        // Brand
        $brands = slugList((string)($_GET['brand'] ?? ''));

        if ($brands) {
            $in = implode(',', array_fill(0, count($brands), '?'));
            $where .= " AND b.slug IN ($in)";
            $params = array_merge($params, $brands);
        }

        // Product type
        $type = trim((string)($_GET['type'] ?? ''));

        if ($type !== '') {
            if (!in_array($type, PRODUCT_TYPES, true)) {
                respond(['success' => false, 'message' => 'Invalid product type.'], 422);
            }
            $where .= " AND p.product_type = ?";
            $params[] = $type;
        }

        // Price range (matches products having a variant within the range)
        foreach (['min_price' => '>=', 'max_price' => '<='] as $field => $operator) {
            $value = trim((string)($_GET[$field] ?? ''));

            if ($value !== '') {
                if (!is_numeric($value) || (float)$value < 0 || (float)$value > 100000) {
                    respond(['success' => false, 'message' => "Invalid $field."], 422);
                }

                $column = $field === 'min_price' ? 'agg.max_price' : 'agg.min_price';
                $where .= " AND $column $operator ?";
                $params[] = (float)$value;
            }
        }

        if (($_GET['in_stock'] ?? '') === '1') {
            $where .= " AND agg.available > 0";
        }

        if (($_GET['offers'] ?? '') === '1') {
            $where .= " AND agg.max_discount_pct IS NOT NULL";
        }

        // Sorting
        $sort = (string)($_GET['sort'] ?? 'newest');

        if (!isset(SORT_OPTIONS[$sort])) {
            respond(['success' => false, 'message' => 'Invalid sort option.'], 422);
        }

        // Pagination
        $perPage = min(48, max(1, (int)($_GET['per_page'] ?? 12)));
        $page = max(1, (int)($_GET['page'] ?? 1));

        $countQuery = $pdo->prepare(
            "SELECT COUNT(*) " . PRODUCT_FROM . " WHERE p.status = 'active' $where"
        );
        $countQuery->execute($params);

        $total = (int)$countQuery->fetchColumn();
        $pages = max(1, (int)ceil($total / $perPage));
        $page = min($page, $pages);

        respond([
            'success' => true,
            'products' => fetchProducts(
                $pdo, $where, $params, SORT_OPTIONS[$sort],
                $perPage, ($page - 1) * $perPage
            ),
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'pages' => $pages
            ]
        ]);
    }

    /*
    |----------------------------------------------------------------------
    | PRODUCT: full detail with variants, images and related products
    |----------------------------------------------------------------------
    */
    if ($action === 'product') {

        $slug = trim((string)($_GET['slug'] ?? ''));

        if (!preg_match('/^[a-z0-9-]{1,200}$/', $slug)) {
            respond(['success' => false, 'message' => 'Invalid product.'], 422);
        }

        $found = fetchProducts($pdo, 'AND p.slug = ?', [$slug], SORT_OPTIONS['newest'], 1);

        if (!$found) {
            respond(['success' => false, 'message' => 'Product not found.'], 404);
        }

        $product = $found[0];

        $descQuery = $pdo->prepare("SELECT description FROM products WHERE id = ?");
        $descQuery->execute([$product['id']]);
        $product['description'] = $descQuery->fetchColumn() ?: null;

        $variantQuery = $pdo->prepare(
            "SELECT v.id, v.sku, v.variant_name, v.color, v.size, v.material,
                    v.frame_shape, v.lens_type, v.sphere, v.cylinder, v.axis,
                    v.add_power, v.price, v.compare_at_price,
                    COALESCE(SUM(GREATEST(i.quantity - i.reserved_quantity, 0)), 0) AS available
             FROM product_variants v
             LEFT JOIN inventory i ON i.variant_id = v.id
             WHERE v.product_id = ? AND v.active = 1
             GROUP BY v.id
             ORDER BY v.created_at ASC, v.sku ASC"
        );
        $variantQuery->execute([$product['id']]);

        $product['variants'] = array_map(static function (array $v): array {
            $available = (int)$v['available'];

            return [
                'id' => $v['id'],
                'sku' => $v['sku'],
                'name' => $v['variant_name'],
                'color' => $v['color'],
                'size' => $v['size'],
                'material' => $v['material'],
                'frame_shape' => $v['frame_shape'],
                'lens_type' => $v['lens_type'],
                'sphere' => $v['sphere'] !== null ? (float)$v['sphere'] : null,
                'cylinder' => $v['cylinder'] !== null ? (float)$v['cylinder'] : null,
                'axis' => $v['axis'] !== null ? (int)$v['axis'] : null,
                'add_power' => $v['add_power'] !== null ? (float)$v['add_power'] : null,
                'price' => (float)$v['price'],
                'compare_at_price' => $v['compare_at_price'] !== null ? (float)$v['compare_at_price'] : null,
                'available' => $available,
                'in_stock' => $available > 0,
                'low_stock' => $available > 0 && $available <= 3
            ];
        }, $variantQuery->fetchAll());

        $imageQuery = $pdo->prepare(
            "SELECT image_url AS url, alt_text AS alt, variant_id
             FROM product_images
             WHERE product_id = ?
             ORDER BY is_primary DESC, sort_order ASC"
        );
        $imageQuery->execute([$product['id']]);
        $product['images'] = $imageQuery->fetchAll();

        $relatedQuery = fetchProducts(
            $pdo,
            'AND c.slug = ? AND p.id <> ?',
            [$product['category']['slug'], $product['id']],
            SORT_OPTIONS['newest'],
            4
        );
        $product['related'] = $relatedQuery;

        respond(['success' => true, 'product' => $product]);
    }

    respond(['success' => false, 'message' => 'Invalid action.'], 400);

} catch (Throwable $e) {

    error_log($e->getMessage());

    respond([
        'success' => false,
        'message' => 'Unable to load the catalog. Please try again later.'
    ], 500);
}
