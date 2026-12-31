<?php

declare(strict_types=1);

require_once __DIR__ . '/_lib/bootstrap.php';
require_once __DIR__ . '/_lib/field_inventory.php';
require_once __DIR__ . '/_lib/products_inventory.php';
require_once __DIR__ . '/_lib/inventory_stock_timeline.php';

products_inventory_ensure_schema();
auth_ensure_column('inventory_receipt_items', 'item_type', "ENUM('ingredient','equipment') NOT NULL DEFAULT 'ingredient' AFTER ingredient_id");

function receipt_item_body(): array
{
    return read_json_body();
}

function receipt_item_find(array $user, int $id): array
{
    $statement = db()->prepare(
        'SELECT i.*, r.store_id, r.status FROM inventory_receipt_items i
         INNER JOIN inventory_receipts r ON r.id=i.receipt_id WHERE i.id=:id LIMIT 1'
    );
    $statement->execute(['id' => $id]);
    $item = $statement->fetch();
    if (!$item) respond_error('Không tìm thấy dòng hàng.', 404);
    field_inventory_require_store($user, (string) $item['store_id']);
    return $item;
}

function receipt_item_product(string $storeId, array $body): array
{
    $itemType = strtolower(trim((string) ($body['itemType'] ?? 'ingredient')));
    if ($itemType === 'equipment') {
        $name = trim((string) ($body['productName'] ?? $body['itemName'] ?? ''));
        $unit = trim((string) ($body['unit'] ?? ''));
        if ($name === '' || $unit === '') respond_error('Ten va don vi vat dung la bat buoc.', 422);
        return ['id' => null, 'product_code' => trim((string) ($body['productCode'] ?? '')), 'product_name' => $name, 'unit' => $unit, 'item_type' => 'equipment'];
    }
    $productId = trim((string) ($body['ingredientId'] ?? $body['productId'] ?? ''));
    $productCode = trim((string) ($body['ingredientCode'] ?? $body['productCode'] ?? ''));
    $statement = db()->prepare(
        'SELECT id,ingredient_code AS product_code,ingredient_name AS product_name,COALESCE(NULLIF(purchase_unit,""),unit) AS unit FROM ingredients
         WHERE store_id=:store_id AND is_active=1 AND (id=:product_id OR ingredient_code=:product_code) LIMIT 1'
    );
    $statement->execute(['store_id' => $storeId, 'product_id' => $productId, 'product_code' => $productCode]);
    $product = $statement->fetch();
    if (!$product) respond_error('Nguyen lieu khong ton tai tai khu vuc nay.', 422);
    $product['item_type'] = 'ingredient';
    return $product;
}

function receipt_item_values(array $body): array
{
    $quantity = field_inventory_nullable_decimal($body['quantity'] ?? null);
    $unitPrice = field_inventory_nullable_decimal($body['unitPrice'] ?? $body['unitCost'] ?? null);
    if ($quantity === null || $quantity <= 0 || $unitPrice === null || $unitPrice < 0) {
        respond_error('Số lượng phải lớn hơn 0 và đơn giá không được âm.', 422);
    }
    return [$quantity, $unitPrice, round($quantity * $unitPrice, 2)];
}

function receipt_item_recalculate(string $id): void
{
    $statement = db()->prepare(
        'UPDATE inventory_receipts r
         SET total_quantity=(SELECT COALESCE(SUM(i.quantity),0) FROM inventory_receipt_items i WHERE i.receipt_id=r.id),
             total_amount=(SELECT COALESCE(SUM(i.quantity*i.unit_cost),0) FROM inventory_receipt_items i WHERE i.receipt_id=r.id),
             updated_at=NOW() WHERE r.id=:id'
    );
    $statement->execute(['id' => $id]);
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$user = field_inventory_require_permission('inventory_receipts.explain');
$body = receipt_item_body();

if ($method === 'POST') {
    $receiptId = trim((string) ($body['receiptId'] ?? ''));
    $receipt = field_inventory_require_receipt($user, $receiptId);
    field_inventory_assert_receipt_editable($user, $receipt);
    if (!in_array($receipt['status'], ['pending_explanation', 'draft'], true)) {
        respond_error('Phiếu đã khóa.', 409);
    }
    if (($receipt['entry_source'] ?? '') === 'mobile_photo'
        && ($body['itemType'] ?? 'ingredient') !== ($receipt['warehouse_type'] ?? 'ingredient')) {
        respond_error('Loại hàng không khớp với kho đã chọn. Vui lòng tải lại phiếu.', 409);
    }
    $product = receipt_item_product((string) $receipt['store_id'], $body);
    [$quantity, $unitPrice, $lineTotal] = receipt_item_values($body);
    $statement = db()->prepare(
        'INSERT INTO inventory_receipt_items
         (receipt_id,product_id,ingredient_id,item_type,product_code,product_name,unit,quantity,unit_cost,line_total,note)
         VALUES (:receipt,NULL,:ingredient,:item_type,:code,:name,:unit,:quantity,:price,:total,:note)'
    );
    $statement->execute([
        'receipt' => $receiptId, 'ingredient' => $product['id'], 'item_type' => $product['item_type'], 'code' => $product['product_code'],
        'name' => $product['product_name'], 'unit' => $product['unit'], 'quantity' => $quantity,
        'price' => $unitPrice, 'total' => $lineTotal, 'note' => trim((string) ($body['note'] ?? '')) ?: null,
    ]);
    receipt_item_recalculate($receiptId);
    respond_ok(['item' => end(field_inventory_load_items($receiptId))], 201);
}

$id = (int) ($_GET['id'] ?? $body['id'] ?? 0);
$existing = receipt_item_find($user, $id);
if ($existing['status'] === 'completed' && in_array($method, ['PUT', 'PATCH'], true)) {
    if (!field_inventory_is_admin($user)) respond_error('Chỉ admin được sửa phiếu đã nhập.', 403);
    $pdo = db(); $pdo->beginTransaction();
    try {
        $lock = $pdo->prepare('SELECT status,store_id,receipt_date FROM inventory_receipts WHERE id=:id FOR UPDATE');
        $lock->execute(['id' => $existing['receipt_id']]);
        $receiptHeader=$lock->fetch();
        if (!$receiptHeader || $receiptHeader['status'] !== 'completed') throw new RuntimeException('Trạng thái phiếu đã thay đổi.');
        $lock = $pdo->prepare('SELECT * FROM inventory_receipt_items WHERE id=:id FOR UPDATE');
        $lock->execute(['id' => $id]); $existing = $lock->fetch();
        if (!$existing) throw new RuntimeException('Dòng hàng không còn tồn tại.');
        [$quantity, $unitPrice, $lineTotal] = receipt_item_values($body + ['quantity' => $existing['quantity'], 'unitPrice' => $existing['unit_cost']]);
        if ($existing['ingredient_id']) {
            $lock = $pdo->prepare('SELECT * FROM ingredients WHERE id=:id FOR UPDATE');
            $lock->execute(['id' => $existing['ingredient_id']]); $ingredient = $lock->fetch();
            if (!$ingredient) throw new RuntimeException('Không tìm thấy nguyên liệu.');
            $lock = $pdo->prepare('SELECT * FROM inventory_stock_movements WHERE receipt_item_id=:id FOR UPDATE');
            $lock->execute(['id' => $id]); $movement = $lock->fetch();
            if ($movement) {
                $base = round($quantity * max(0.000001, (float) ($ingredient['purchase_to_base_factor'] ?? 1)), 3);
                if(abs($base-(float)$movement['quantity'])>=0.0005) inventory_stock_require_open_date($pdo,(string)$receiptHeader['store_id'],(string)$ingredient['id'],(string)$receiptHeader['receipt_date']);
                $stock = round((float) $ingredient['stock_quantity'] + $base - (float) $movement['quantity'], 3);
                if ($stock < 0) throw new InvalidArgumentException('Điều chỉnh làm tồn kho âm.');
                $pdo->prepare('UPDATE ingredients SET stock_quantity=:stock,updated_at=NOW() WHERE id=:id')->execute(['stock' => $stock, 'id' => $ingredient['id']]);
                $pdo->prepare('UPDATE inventory_stock_movements SET quantity=:quantity,stock_after=stock_before+:amount WHERE id=:id')->execute(['quantity' => $base, 'amount' => $base, 'id' => $movement['id']]);
            }
        }
        $pdo->prepare('UPDATE inventory_receipt_items SET quantity=:quantity,unit_cost=:cost,line_total=:total,note=:note,updated_at=NOW() WHERE id=:id')->execute(['quantity' => $quantity, 'cost' => $unitPrice, 'total' => $lineTotal, 'note' => trim((string) ($body['note'] ?? $existing['note'])) ?: null, 'id' => $id]);
        receipt_item_recalculate((string) $existing['receipt_id']); $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($error instanceof InvalidArgumentException) respond_error($error->getMessage(), 422);
        throw $error;
    }
    respond_ok(['items' => field_inventory_load_items((string) $existing['receipt_id'])]);
}

field_inventory_assert_receipt_editable(
    $user,
    field_inventory_require_receipt($user, (string) $existing['receipt_id'])
);
if (!in_array($existing['status'], ['pending_explanation', 'draft'], true)) {
    respond_error('Phiếu đã khóa.', 409);
}

if (in_array($method, ['PUT', 'PATCH'], true)) {
    $product = receipt_item_product((string) $existing['store_id'], $body + [
        'ingredientId' => $existing['ingredient_id'] ?? $existing['product_id'], 'productCode' => $existing['product_code'],
    ]);
    [$quantity, $unitPrice, $lineTotal] = receipt_item_values($body + [
        'quantity' => $existing['quantity'], 'unitPrice' => $existing['unit_cost'],
    ]);
    $statement = db()->prepare(
        'UPDATE inventory_receipt_items SET product_id=NULL,ingredient_id=:ingredient,item_type=:item_type,product_code=:code,product_name=:name,
         unit=:unit,quantity=:quantity,unit_cost=:price,line_total=:total,note=:note,updated_at=NOW() WHERE id=:id'
    );
    $statement->execute([
        'id' => $id, 'ingredient' => $product['id'], 'item_type' => $product['item_type'], 'code' => $product['product_code'], 'name' => $product['product_name'],
        'unit' => $product['unit'], 'quantity' => $quantity, 'price' => $unitPrice, 'total' => $lineTotal,
        'note' => trim((string) ($body['note'] ?? $existing['note'])) ?: null,
    ]);
    receipt_item_recalculate((string) $existing['receipt_id']);
    respond_ok(['items' => field_inventory_load_items((string) $existing['receipt_id'])]);
}

if ($method === 'DELETE') {
    $statement = db()->prepare('DELETE FROM inventory_receipt_items WHERE id=:id');
    $statement->execute(['id' => $id]);
    receipt_item_recalculate((string) $existing['receipt_id']);
    respond_ok(['deleted' => true]);
}

respond_error('Method not allowed', 405);
