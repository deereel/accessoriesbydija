<?php
header('Content-Type: application/json');

require_once __DIR__ . '/../../app/config/database.php';

$method = $_SERVER['REQUEST_METHOD'];
if ($method !== 'POST') {
    echo json_encode(['success' => false, 'message' => 'Method not allowed']);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true);
$code = isset($input['code']) ? trim($input['code']) : '';
$subtotal = isset($input['subtotal']) ? (float)$input['subtotal'] : 0.0;

if ($code === '' || $subtotal <= 0) {
    echo json_encode(['success' => false, 'message' => 'Invalid request']);
    exit;
}

try {
    // Find promo by code (case-insensitive)
    $stmt = $pdo->prepare("SELECT id, code, type, value, min_order_amount, max_discount, start_date, end_date, usage_limit, usage_count, is_active
                           FROM promo_codes WHERE UPPER(code) = UPPER(?) LIMIT 1");
    $stmt->execute([$code]);
    $promo = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$promo) {
        echo json_encode(['success' => false, 'message' => 'Promo code not found']);
        exit;
    }

    if (!(int)$promo['is_active']) {
        echo json_encode(['success' => false, 'message' => 'Promo code is inactive']);
        exit;
    }

    $now = date('Y-m-d H:i:s');
    if (!empty($promo['start_date']) && $now < $promo['start_date']) {
        echo json_encode(['success' => false, 'message' => 'Promo not yet active']);
        exit;
    }
    if (!empty($promo['end_date']) && $now > $promo['end_date']) {
        echo json_encode(['success' => false, 'message' => 'Promo has expired']);
        exit;
    }

    if (!empty($promo['usage_limit']) && (int)$promo['usage_limit'] > 0) {
        if ((int)$promo['usage_count'] >= (int)$promo['usage_limit']) {
            echo json_encode(['success' => false, 'message' => 'Promo usage limit reached']);
            exit;
        }
    }

    $minOrder = isset($promo['min_order_amount']) ? (float)$promo['min_order_amount'] : 0.0;
    if ($minOrder > 0 && $subtotal < $minOrder) {
        echo json_encode(['success' => false, 'message' => 'Order does not meet the minimum amount for this promo']);
        exit;
    }

    $type = strtolower($promo['type']) === 'percent' ? 'percent' : 'amount';
    $value = (float)$promo['value'];

    // Determine the discount base: exclude sale-slashed products when cart items are provided.
    // Promo codes must not affect products whose price is already slashed with a sale option.
    $discountBase = $subtotal;
    $items = isset($input['items']) && is_array($input['items']) ? $input['items'] : [];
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
            $price = isset($item['price']) ? (float)$item['price'] : 0.0;
            $qty = isset($item['quantity']) ? (int)$item['quantity'] : 0;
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
        if ($value <= 0) {
            echo json_encode(['success' => false, 'message' => 'Invalid promo value']);
            exit;
        }
        $discount = round($discountBase * ($value / 100.0), 2);
        $maxCap = isset($promo['max_discount']) ? (float)$promo['max_discount'] : 0.0;
        if ($maxCap > 0 && $discount > $maxCap) {
            $discount = $maxCap;
        }
    } else { // amount
        $discount = max(0.0, $value);
    }

    // Ensure discount does not exceed the discount base
    if ($discount > $discountBase) {
        $discount = $discountBase;
    }

    echo json_encode([
        'success' => true,
        'type' => $type,
        'value' => $value,
        'discount' => (float)$discount
    ]);
    exit;

} catch (PDOException $e) {
    echo json_encode(['success' => false, 'message' => 'Database error']);
    exit;
}
