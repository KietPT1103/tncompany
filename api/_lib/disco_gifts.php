<?php

declare(strict_types=1);

function disco_gifts_store(array $store): bool
{
    foreach (['id', 'name'] as $key) {
        if (preg_match('/^disco[ _-]*[12]$/iD', trim((string) ($store[$key] ?? '')))) {
            return true;
        }
    }
    return false;
}

function disco_gifts_quantity($value): int
{
    if (!is_numeric($value) || !is_finite((float) $value) || $value < 1 || $value > 1000 || floor((float) $value) !== (float) $value) {
        throw new DomainException('Số lượng ly khuyến mãi không hợp lệ.', 422);
    }
    return (int) $value;
}

function disco_gifts_draft(array $store, $value): array
{
    if (!disco_gifts_store($store) || !is_array($value) || count($value) > 1000) {
        throw new DomainException('Chương trình mua 1 tặng 1 chỉ áp dụng tại Disco 1 và Disco 2.', 422);
    }
    if (empty($store['discoGiftsEnabled'])) return [];
    $choices = [];
    foreach ($value as $choice) {
        $purchaseId = $choice['purchaseId'] ?? null;
        $giftId = $choice['giftId'] ?? null;
        if (!is_string($purchaseId) || !is_string($giftId)
            || trim($purchaseId) === '' || trim($giftId) === '' || strlen($purchaseId) > 400 || strlen($giftId) > 400) {
            throw new DomainException('Món mua hoặc ly tặng không hợp lệ.', 422);
        }
        $choices[] = ['purchaseId' => $purchaseId, 'giftId' => $giftId, 'quantity' => disco_gifts_quantity($choice['quantity'] ?? null)];
    }
    return $choices;
}

function disco_gifts_validate_bill(PDO $pdo, array $store, array $items): void
{
    $gifts = array_filter($items, static fn($item) => isset($item['giftForMenuId']));
    if (!$gifts) return;
    if (!disco_gifts_store($store)) {
        throw new DomainException('Chương trình mua 1 tặng 1 chỉ áp dụng tại Disco 1 và Disco 2.', 422);
    }
    if (empty($store['discoGiftsEnabled'])) {
        throw new DomainException('Quầy ' . $store['name'] . ' đã tắt Mua 1 tặng 1. Vui lòng cập nhật giỏ hàng trước khi thanh toán.', 409);
    }

    $statement = $pdo->prepare(
        "SELECT p.product_code, p.price, c.name AS category_name, c.counts_as_cup
         FROM products p LEFT JOIN categories c ON c.id = p.category_id
         WHERE p.store_id = ? AND p.is_selling = 1 AND p.item_type = 'product' AND p.price > 0
         AND COALESCE(c.is_hidden, 0) = 0"
    );
    $statement->execute([$store['id']]);
    $prices = [];
    foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $product) {
        $category = trim((string) $product['category_name']);
        if (($product['counts_as_cup'] !== null && !(bool) $product['counts_as_cup'])
            || preg_match('/^(topping|bánh|đồ ăn|món ăn|thức ăn)(\s|$)/iu', $category)) continue;
        $prices[$product['product_code']] = (float) $product['price'];
    }

    $remaining = [];
    foreach ($items as $item) {
        $menuId = $item['menuId'] ?? null;
        if (!is_string($menuId) || !isset($prices[$menuId]) || isset($item['giftForMenuId'])) continue;
        $basePrice = (float) ($item['basePrice'] ?? $item['price'] ?? 0);
        if ($basePrice <= 0) continue;
        $remaining[$menuId][] = [
            'price' => min($basePrice, $prices[$menuId]),
            'quantity' => disco_gifts_quantity($item['quantity'] ?? null),
        ];
    }
    foreach ($gifts as $gift) {
        $purchaseId = $gift['giftForMenuId'];
        $giftId = $gift['menuId'] ?? null;
        $quantity = disco_gifts_quantity($gift['quantity'] ?? null);
        if (!is_string($purchaseId) || !is_string($giftId) || !isset($prices[$giftId], $remaining[$purchaseId])
            || (float) ($gift['price'] ?? -1) !== 0.0 || (float) ($gift['lineTotal'] ?? -1) !== 0.0) {
            throw new DomainException('Ly tặng không hợp lệ. Kiểm tra lại khuyến mãi trong giỏ hàng.', 422);
        }
        foreach ($remaining[$purchaseId] as &$purchase) {
            if ($purchase['price'] < $prices[$giftId]) continue;
            $matched = min($purchase['quantity'], $quantity);
            $purchase['quantity'] -= $matched;
            $quantity -= $matched;
            if ($quantity === 0) break;
        }
        unset($purchase);
        if ($quantity !== 0) {
            throw new DomainException('Mỗi ly mua chỉ tặng một ly đồng giá hoặc thấp hơn.', 422);
        }
    }
}
