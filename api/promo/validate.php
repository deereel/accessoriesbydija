<?php
header('Content-Type: application/json');
session_start();

require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../app/config/security.php';

/**
 * POST /api/promo/validate.php
 * Validates a promo code
 * 
 * Expected JSON:
 * {
 *   "code": "DISCOUNT20"
 * }
 */

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed']);
    exit;
}

try {
    $data = json_decode(file_get_contents('php://input'), true);

    // Validate CSRF token
    if (!isset($data['csrf_token']) || !validateCSRFToken($data['csrf_token'])) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Invalid CSRF token']);
        exit;
    }

    if (empty($data['code'])) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Code is required']);
        exit;
    }

    $code = strtoupper(trim($data['code']));
    $subtotal = isset($data['subtotal']) ? floatval($data['subtotal']) : 0.0;

    $stmt = $pdo->prepare("SELECT * FROM promo_codes 
                           WHERE code = ? 
                           AND is_active = 1 
                           AND start_date <= NOW() 
                           AND end_date >= NOW()");
    $stmt->execute([$code]);
    $promo = $stmt->fetch();

    if (!$promo) {
        echo json_encode(['success' => false, 'message' => 'Promo code not found or expired']);
        exit;
    }

    // Check usage limit
    if ($promo['usage_limit'] && $promo['usage_count'] >= $promo['usage_limit']) {
        echo json_encode(['success' => false, 'message' => 'Promo code limit exceeded']);
        exit;
    }

    // Return discount details
    // Compute discount based on subtotal if provided
    $type = $promo['type']; // 'percent' or 'amount'
    $value = floatval($promo['value']);
    $min_order = floatval($promo['min_order_amount'] ?? 0);
    $max_discount = isset($promo['max_discount']) ? floatval($promo['max_discount']) : null;

    if ($min_order > 0 && $subtotal < $min_order) {
        echo json_encode(['success' => false, 'message' => 'Order does not meet minimum amount for this promo', 'min_order_amount' => $min_order]);
        exit;
    }

    // Determine the discount base: exclude sale-slashed products when cart items are provided.
    // Promo codes must not affect products whose price is already slashed with a sale option.
    $discountBase = $subtotal;
    $items = isset($data['items']) && is_array($data['items']) ? $data['items'] : [];
    if (!empty($items)) {
        $itemIds = array_unique(array_map('intval', array_column($items, 'product_id')));
        $itemIds = array_values(array_filter($itemIds, function ($id) { return $id > 0; }));
        $saleStatus = [];
        if (!empty($itemIds)) {
            $placeholders = implode(',', array_fill(0, count($itemIds), '?'));
            $sStmt = $pdo->prepare("SELECT id, is_on_sale, sale_end_date FROM products WHERE id IN ($placeholders)");
            $sStmt->execute($itemIds);
            foreach ($sStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $saleStatus[$row['id']] = $row;
            }
        }
        $now = date('Y-m-d H:i:s');
        $regularSubtotal = 0.0;
        foreach ($items as $item) {
            $price = isset($item['price']) ? floatval($item['price']) : 0.0;
            $qty = isset($item['quantity']) ? intval($item['quantity']) : 0;
            $itemTotal = $price * $qty;
            $pid = intval($item['product_id'] ?? 0);
            $isOnSale = !empty($saleStatus[$pid]['is_on_sale']);
            $saleEndDate = $saleStatus[$pid]['sale_end_date'] ?? null;
            $isActiveSale = $isOnSale && ($saleEndDate === null || $saleEndDate === '' || $saleEndDate >= $now);
            if (!$isActiveSale) {
                $regularSubtotal += $itemTotal;
            }
        }
        $discountBase = $regularSubtotal;
    }

    $discount = 0.0;
    if ($type === 'percent') {
        $discount = ($discountBase * ($value / 100.0));
        if ($max_discount !== null && $max_discount > 0) {
            $discount = min($discount, $max_discount);
        }
    } else {
        $discount = $value;
    }

    // Cap discount to the discount base
    if ($discount > $discountBase) $discount = $discountBase;

    $discount = round($discount, 2);

    echo json_encode([
        'success' => true,
        'code' => $promo['code'],
        'type' => $type,
        'value' => $value,
        'discount' => $discount,
        'min_order_amount' => $min_order,
        'max_discount' => $max_discount,
        'message' => 'Promo code is valid'
    ]);

} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['valid' => false, 'message' => 'Database error']);
}
?>
