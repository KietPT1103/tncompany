<?php

declare(strict_types=1);
require_once __DIR__.'/vietnam_time.php';

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/ingredients.php';

function products_inventory_ensure_schema(): void
{
    static $ensured = false;

    if ($ensured) {
        return;
    }

    auth_ensure_column('products', 'stock_quantity', 'DECIMAL(15,3) NOT NULL DEFAULT 0 AFTER is_selling');
    auth_ensure_column('products', 'unit', 'VARCHAR(50) NULL AFTER stock_quantity');
    auth_ensure_column('products', 'description', 'TEXT NULL AFTER unit');
    auth_ensure_column('products', 'item_type', "ENUM('product','ingredient') NOT NULL DEFAULT 'product' AFTER description");

    db()->exec(
        'CREATE TABLE IF NOT EXISTS product_components (
            id BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
            store_id VARCHAR(32) NOT NULL,
            product_id VARCHAR(64) NOT NULL,
            component_product_id VARCHAR(64) NOT NULL,
            quantity DECIMAL(15,3) NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_product_component (product_id, component_product_id),
            KEY idx_product_components_store (store_id),
            KEY idx_product_components_product (product_id),
            KEY idx_product_components_component (component_product_id),
            CONSTRAINT fk_product_components_store FOREIGN KEY (store_id) REFERENCES stores(id) ON DELETE CASCADE,
            CONSTRAINT fk_product_components_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE,
            CONSTRAINT fk_product_components_component FOREIGN KEY (component_product_id) REFERENCES products(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

    db()->exec(
        'CREATE TABLE IF NOT EXISTS inventory_receipts (
            id VARCHAR(64) PRIMARY KEY,
            store_id VARCHAR(32) NOT NULL,
            receipt_code VARCHAR(100) NOT NULL,
            receipt_date DATE NOT NULL,
            status ENUM("draft", "completed") NOT NULL DEFAULT "draft",
            note TEXT NULL,
            total_amount DECIMAL(15,2) NOT NULL DEFAULT 0,
            completed_at DATETIME NULL,
            completed_by VARCHAR(255) NULL,
            created_by VARCHAR(255) NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_inventory_receipts_code (store_id, receipt_code),
            KEY idx_inventory_receipts_store_date (store_id, receipt_date),
            KEY idx_inventory_receipts_store_status (store_id, status),
            CONSTRAINT fk_inventory_receipts_store FOREIGN KEY (store_id) REFERENCES stores(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

    db()->exec(
        'CREATE TABLE IF NOT EXISTS inventory_receipt_items (
            id BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
            receipt_id VARCHAR(64) NOT NULL,
            product_id VARCHAR(64) NOT NULL,
            product_code VARCHAR(100) NOT NULL,
            product_name VARCHAR(255) NOT NULL,
            quantity DECIMAL(15,3) NOT NULL DEFAULT 0,
            unit_cost DECIMAL(15,2) NOT NULL DEFAULT 0,
            line_total DECIMAL(15,2) NOT NULL DEFAULT 0,
            note TEXT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_inventory_receipt_items_receipt (receipt_id),
            KEY idx_inventory_receipt_items_product (product_id),
            CONSTRAINT fk_inventory_receipt_items_receipt FOREIGN KEY (receipt_id) REFERENCES inventory_receipts(id) ON DELETE CASCADE,
            CONSTRAINT fk_inventory_receipt_items_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

    db()->exec(
        'CREATE TABLE IF NOT EXISTS inventory_consumptions (
            id VARCHAR(64) PRIMARY KEY,
            store_id VARCHAR(32) NOT NULL,
            source_type ENUM("sales_report") NOT NULL DEFAULT "sales_report",
            source_file_name VARCHAR(255) NOT NULL,
            source_hash CHAR(64) NOT NULL,
            report_start_date DATE NULL,
            report_end_date DATE NULL,
            source_item_count INT NOT NULL DEFAULT 0,
            applied_item_count INT NOT NULL DEFAULT 0,
            total_consumed_quantity DECIMAL(15,3) NOT NULL DEFAULT 0,
            total_consumed_cost DECIMAL(15,2) NOT NULL DEFAULT 0,
            note TEXT NULL,
            created_by VARCHAR(255) NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_inventory_consumptions_hash (store_id, source_hash),
            KEY idx_inventory_consumptions_store_created (store_id, created_at),
            CONSTRAINT fk_inventory_consumptions_store FOREIGN KEY (store_id) REFERENCES stores(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

    db()->exec(
        'CREATE TABLE IF NOT EXISTS inventory_consumption_items (
            id BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
            consumption_id VARCHAR(64) NOT NULL,
            product_id VARCHAR(64) NOT NULL,
            product_code VARCHAR(100) NOT NULL,
            product_name VARCHAR(255) NOT NULL,
            consumed_quantity DECIMAL(15,3) NOT NULL DEFAULT 0,
            stock_before DECIMAL(15,3) NOT NULL DEFAULT 0,
            stock_after DECIMAL(15,3) NOT NULL DEFAULT 0,
            cost_unit DECIMAL(15,2) NOT NULL DEFAULT 0,
            line_cost DECIMAL(15,2) NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_inventory_consumption_items_consumption (consumption_id),
            KEY idx_inventory_consumption_items_product (product_id),
            CONSTRAINT fk_inventory_consumption_items_consumption FOREIGN KEY (consumption_id) REFERENCES inventory_consumptions(id) ON DELETE CASCADE,
            CONSTRAINT fk_inventory_consumption_items_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

    db()->exec(
        'CREATE TABLE IF NOT EXISTS inventory_checks (
            id VARCHAR(64) PRIMARY KEY,
            store_id VARCHAR(32) NOT NULL,
            check_code VARCHAR(100) NOT NULL,
            check_date DATE NOT NULL,
            status ENUM("draft", "completed", "cancelled") NOT NULL DEFAULT "draft",
            note TEXT NULL,
            counted_item_count INT NOT NULL DEFAULT 0,
            total_actual_quantity DECIMAL(15,3) NOT NULL DEFAULT 0,
            total_variance_quantity DECIMAL(15,3) NOT NULL DEFAULT 0,
            increase_quantity_total DECIMAL(15,3) NOT NULL DEFAULT 0,
            decrease_quantity_total DECIMAL(15,3) NOT NULL DEFAULT 0,
            variance_value_total DECIMAL(15,2) NOT NULL DEFAULT 0,
            completed_at DATETIME NULL,
            completed_by VARCHAR(255) NULL,
            created_by VARCHAR(255) NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_inventory_checks_code (store_id, check_code),
            KEY idx_inventory_checks_store_date (store_id, check_date),
            KEY idx_inventory_checks_store_status (store_id, status),
            CONSTRAINT fk_inventory_checks_store FOREIGN KEY (store_id) REFERENCES stores(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

    db()->exec(
        'CREATE TABLE IF NOT EXISTS inventory_check_items (
            id BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
            check_id VARCHAR(64) NOT NULL,
            product_id VARCHAR(64) NOT NULL,
            product_code VARCHAR(100) NOT NULL,
            product_name VARCHAR(255) NOT NULL,
            system_quantity DECIMAL(15,3) NOT NULL DEFAULT 0,
            is_counted TINYINT(1) NOT NULL DEFAULT 0,
            actual_quantity DECIMAL(15,3) NOT NULL DEFAULT 0,
            variance_quantity DECIMAL(15,3) NOT NULL DEFAULT 0,
            unit_cost DECIMAL(15,2) NOT NULL DEFAULT 0,
            variance_value DECIMAL(15,2) NOT NULL DEFAULT 0,
            note TEXT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_inventory_check_items_check (check_id),
            KEY idx_inventory_check_items_product (product_id),
            CONSTRAINT fk_inventory_check_items_check FOREIGN KEY (check_id) REFERENCES inventory_checks(id) ON DELETE CASCADE,
            CONSTRAINT fk_inventory_check_items_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

    auth_ensure_column('inventory_check_items', 'resolution_type', "VARCHAR(32) NOT NULL DEFAULT 'adjustment'");
    auth_ensure_column('inventory_check_items', 'is_counted', 'TINYINT(1) NOT NULL DEFAULT 0 AFTER system_quantity');
    ingredients_ensure_schema();

    $ensured = true;
}

function products_inventory_parse_decimal($value, int $scale = 3): float
{
    if (is_string($value)) {
        $value = str_replace(',', '.', trim($value));
    }

    if (!is_numeric($value)) {
        return 0.0;
    }

    return round((float) $value, $scale);
}

function products_inventory_find_product(string $storeId, string $productCode): ?array
{
    products_inventory_ensure_schema();

    $statement = db()->prepare(
        'SELECT p.*, c.name AS category_name
         FROM products p
         LEFT JOIN categories c ON c.id = p.category_id
         WHERE p.store_id = :store_id
           AND p.product_code = :product_code
         LIMIT 1'
    );
    $statement->execute([
        'store_id' => $storeId,
        'product_code' => $productCode,
    ]);

    $row = $statement->fetch();
    return $row ?: null;
}

function products_inventory_replace_components(string $storeId, string $productId, string $productCode, array $components): void
{
    products_inventory_ensure_schema();

    $delete = db()->prepare('DELETE FROM product_ingredients WHERE store_id = :store_id AND product_id = :product_id');
    $delete->execute([
        'store_id' => $storeId,
        'product_id' => $productId,
    ]);

    if ($components === []) {
        return;
    }

    $findComponent = db()->prepare(
        'SELECT id, ingredient_code
         FROM ingredients
         WHERE store_id = :store_id
           AND ingredient_code = :ingredient_code
         LIMIT 1'
    );
    $insert = db()->prepare(
        'INSERT INTO product_ingredients (store_id, product_id, ingredient_id, quantity)
         VALUES (:store_id, :product_id, :ingredient_id, :quantity)'
    );

    $seen = [];

    foreach ($components as $component) {
        $componentCode = trim((string) ($component['productCode'] ?? ''));
        $quantity = products_inventory_parse_decimal($component['quantity'] ?? null);

        if ($componentCode === '' || $quantity <= 0) {
            continue;
        }

        if (strcasecmp($componentCode, $productCode) === 0) {
            continue;
        }

        $findComponent->execute([
            'store_id' => $storeId,
            'ingredient_code' => $componentCode,
        ]);
        $componentRow = $findComponent->fetch();
        $findComponent->closeCursor();
        if (!$componentRow) {
            continue;
        }

        $ingredientId = (string) $componentRow['id'];
        if (isset($seen[$ingredientId])) {
            continue;
        }

        $seen[$ingredientId] = true;

        $insert->execute([
            'store_id' => $storeId,
            'product_id' => $productId,
            'ingredient_id' => $ingredientId,
            'quantity' => $quantity,
        ]);
    }
}

function products_inventory_load_components(string $storeId, array $productIds): array
{
    products_inventory_ensure_schema();

    if ($productIds === []) {
        return [];
    }

    $placeholders = implode(', ', array_fill(0, count($productIds), '?'));
    $params = array_merge([$storeId], $productIds);

    $statement = db()->prepare(
        sprintf(
            'SELECT
                pi.product_id,
                ingredient.ingredient_code AS component_product_code,
                ingredient.ingredient_name AS component_product_name,
                COALESCE(NULLIF(ingredient.base_unit,""),ingredient.unit) AS component_unit,
                CASE
                  WHEN ingredient.conversion_output_quantity>0 AND EXISTS(
                    SELECT 1 FROM ingredient_components cost_part WHERE cost_part.parent_ingredient_id=ingredient.id
                  ) THEN (
                    SELECT SUM(COALESCE(cost_source.cost,0)*cost_part.input_quantity)
                    FROM ingredient_components cost_part
                    JOIN ingredients cost_source ON cost_source.id=cost_part.component_ingredient_id
                    WHERE cost_part.parent_ingredient_id=ingredient.id
                  )/ingredient.conversion_output_quantity
                  WHEN source.id IS NOT NULL AND ingredient.conversion_input_quantity>0 AND ingredient.conversion_output_quantity>0
                  THEN source.cost*ingredient.conversion_input_quantity/ingredient.conversion_output_quantity
                  ELSE ingredient.cost
                END AS component_cost,
                ingredient.stock_quantity AS component_stock_quantity,
                source.ingredient_code AS conversion_source_code,
                source.ingredient_name AS conversion_source_name,
                COALESCE(NULLIF(source.base_unit,""),source.unit) AS conversion_source_unit,
                ingredient.conversion_input_quantity,
                ingredient.conversion_output_quantity,
                pi.quantity
             FROM product_ingredients pi
             INNER JOIN products parent
               ON parent.id COLLATE utf8mb4_unicode_ci = pi.product_id COLLATE utf8mb4_unicode_ci
             INNER JOIN ingredients ingredient
               ON ingredient.id COLLATE utf8mb4_unicode_ci = pi.ingredient_id COLLATE utf8mb4_unicode_ci
             LEFT JOIN ingredients source
               ON source.id COLLATE utf8mb4_unicode_ci = ingredient.conversion_source_ingredient_id COLLATE utf8mb4_unicode_ci
             WHERE pi.store_id = ?
               AND pi.product_id IN (%s)
             ORDER BY ingredient.ingredient_name ASC',
            $placeholders
        )
    );
    $statement->execute($params);

    $grouped = [];

    foreach ($statement->fetchAll() as $row) {
        $productId = (string) $row['product_id'];
        $cost = $row['component_cost'] !== null ? (float) $row['component_cost'] : 0.0;
        $quantity = (float) $row['quantity'];

        $grouped[$productId][] = [
            'productCode' => (string) $row['component_product_code'],
            'productName' => (string) $row['component_product_name'],
            'unit' => (string) ($row['component_unit'] ?? ''),
            'quantity' => $quantity,
            'cost' => $cost,
            'stockQuantity' => $row['component_stock_quantity'] !== null ? (float) $row['component_stock_quantity'] : 0.0,
            'conversionSourceCode' => $row['conversion_source_code'] ?? null,
            'conversionSourceName' => $row['conversion_source_name'] ?? null,
            'conversionSourceUnit' => $row['conversion_source_unit'] ?? null,
            'conversionInputQuantity' => $row['conversion_input_quantity'] !== null ? (float) $row['conversion_input_quantity'] : null,
            'conversionOutputQuantity' => $row['conversion_output_quantity'] !== null ? (float) $row['conversion_output_quantity'] : null,
            'lineTotal' => round($quantity * $cost, 2),
        ];
    }

    return $grouped;
}

function products_inventory_generate_receipt_code(string $storeId): string
{
    products_inventory_ensure_schema();

    $prefix = 'NK' . (new DateTimeImmutable('now'))->format('Ymd');

    $statement = db()->prepare(
        'SELECT COUNT(*) FROM inventory_receipts WHERE store_id = :store_id AND receipt_code LIKE :prefix'
    );
    $statement->execute([
        'store_id' => $storeId,
        'prefix' => $prefix . '%',
    ]);
    $count = (int) $statement->fetchColumn();

    return sprintf('%s-%03d', $prefix, $count + 1);
}

function products_inventory_generate_check_code(string $storeId): string
{
    products_inventory_ensure_schema();

    $prefix = 'KK' . (new DateTimeImmutable('now'))->format('Ymd');

    $statement = db()->prepare(
        'SELECT COUNT(*) FROM inventory_checks WHERE store_id = :store_id AND check_code LIKE :prefix'
    );
    $statement->execute([
        'store_id' => $storeId,
        'prefix' => $prefix . '%',
    ]);
    $count = (int) $statement->fetchColumn();

    return sprintf('%s-%03d', $prefix, $count + 1);
}

function products_inventory_apply_receipt(string $receiptId): void
{
    products_inventory_ensure_schema();

    $receiptStatement = db()->prepare(
        'SELECT id, status
         FROM inventory_receipts
         WHERE id = :id
         LIMIT 1'
    );
    $receiptStatement->execute(['id' => $receiptId]);
    $receipt = $receiptStatement->fetch();

    if (!$receipt) {
        throw new RuntimeException('Không tìm thấy phiếu nhập.');
    }

    if ((string) $receipt['status'] !== 'completed') {
        throw new RuntimeException('Chỉ có thể cập nhật tồn kho cho phiếu đã hoàn thành.');
    }

    $itemsStatement = db()->prepare(
        'SELECT ingredient_id, quantity, unit_cost
         FROM inventory_receipt_items
         WHERE receipt_id = :receipt_id'
    );
    $itemsStatement->execute(['receipt_id' => $receiptId]);
    $items = $itemsStatement->fetchAll();

    $productStatement = db()->prepare(
        'SELECT id, cost, stock_quantity
         FROM ingredients
         WHERE id = :id
         LIMIT 1
         FOR UPDATE'
    );
    $updateStatement = db()->prepare(
        'UPDATE ingredients
         SET stock_quantity = :stock_quantity,
             cost = :cost,
             updated_at = NOW()
         WHERE id = :id'
    );

    foreach ($items as $item) {
        $productStatement->execute(['id' => (string) $item['ingredient_id']]);
        $product = $productStatement->fetch();
        if (!$product) {
            continue;
        }

        $currentStock = $product['stock_quantity'] !== null ? (float) $product['stock_quantity'] : 0.0;
        $currentCost = $product['cost'] !== null ? (float) $product['cost'] : 0.0;
        $receiptQty = (float) $item['quantity'];
        $receiptCost = (float) $item['unit_cost'];
        $nextStock = $currentStock + $receiptQty;

        if ($nextStock <= 0) {
            $nextCost = $receiptCost;
        } elseif ($currentStock <= 0) {
            $nextCost = $receiptCost;
        } else {
            $nextCost = (($currentStock * $currentCost) + ($receiptQty * $receiptCost)) / $nextStock;
        }

        $updateStatement->execute([
            'id' => (string) $product['id'],
            'stock_quantity' => round($nextStock, 3),
            'cost' => round($nextCost, 2),
        ]);
    }
}

function products_inventory_apply_check(string $checkId): void
{
    products_inventory_ensure_schema();
    require_once __DIR__.'/inventory_stock_timeline.php';

    $checkStatement = db()->prepare(
        'SELECT id, status, store_id, check_date
         FROM inventory_checks
         WHERE id = :id
         LIMIT 1'
    );
    $checkStatement->execute(['id' => $checkId]);
    $check = $checkStatement->fetch();

    if (!$check) {
        throw new RuntimeException('Khong tim thay phieu kiem kho.');
    }

    if ((string) $check['status'] !== 'completed') {
        throw new RuntimeException('Chi co the can bang kho cho phieu da hoan thanh.');
    }

    $itemsStatement = db()->prepare(
        'SELECT ingredient_id, actual_quantity
         FROM inventory_check_items
         WHERE check_id = :check_id'
    );
    $itemsStatement->execute(['check_id' => $checkId]);
    $items = $itemsStatement->fetchAll();
    $events=inventory_stock_events(db(),(string)$check['store_id'],$checkId);

    $lockProduct = db()->prepare(
        'SELECT id, stock_quantity
         FROM ingredients
         WHERE id = :id
         LIMIT 1
         FOR UPDATE'
    );
    $updateProduct = db()->prepare(
        'UPDATE ingredients
         SET stock_quantity = :stock_quantity,
             updated_at = NOW()
         WHERE id = :id'
    );

    foreach ($items as $item) {
        $lockProduct->execute([
            'id' => (string) $item['ingredient_id'],
        ]);
        $product = $lockProduct->fetch();
        if (!$product) {
            continue;
        }

        $updateProduct->execute([
            'id' => (string) $item['ingredient_id'],
            'stock_quantity' => inventory_timeline_approve((float)$product['stock_quantity'],$events[$item['ingredient_id']] ?? [],(string)$check['check_date'],(float)$item['actual_quantity']),
        ]);
    }
}

function products_inventory_normalize_sales_items(array $items): array
{
    $normalized = [];

    foreach ($items as $item) {
        $productCode = trim((string) ($item['productCode'] ?? $item['product_code'] ?? ''));
        $productName = trim((string) ($item['productName'] ?? $item['product_name'] ?? ''));
        $quantity = products_inventory_parse_decimal($item['quantity'] ?? null);

        if ($productCode === '' || $quantity <= 0) {
            continue;
        }

        $normalized[] = [
            'productCode' => $productCode,
            'productName' => $productName,
            'quantity' => $quantity,
        ];
    }

    usort(
        $normalized,
        static function (array $left, array $right): int {
            return strcmp($left['productCode'], $right['productCode']);
        }
    );

    return $normalized;
}

function products_inventory_build_consumption_source_hash(
    string $storeId,
    string $fileName,
    ?string $startDate,
    ?string $endDate,
    array $salesItems
): string {
    return hash(
        'sha256',
        json_encode(
            [
                'storeId' => $storeId,
                'fileName' => $fileName,
                'startDate' => $startDate,
                'endDate' => $endDate,
                'salesItems' => $salesItems,
            ],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        )
    );
}

function products_inventory_consumption_catalog(string $storeId): array
{
    products_inventory_ensure_schema();
    $productsStatement = db()->prepare(
        'SELECT id, product_code, product_name, cost, stock_quantity
         FROM products
         WHERE store_id = :store_id'
    );
    $productsStatement->execute([
        'store_id' => $storeId,
    ]);

    $productsById = [];
    $productsByCode = [];

    foreach ($productsStatement->fetchAll() as $row) {
        $productId = (string) $row['id'];
        $productCode = (string) $row['product_code'];
        $product = [
            'id' => $productId,
            'productCode' => $productCode,
            'productName' => (string) $row['product_name'],
            'cost' => $row['cost'] !== null ? (float) $row['cost'] : 0.0,
            'stockQuantity' => $row['stock_quantity'] !== null ? (float) $row['stock_quantity'] : 0.0,
        ];

        $productsById[$productId] = $product;
        $productsByCode[$productCode] = $product;
    }

    $componentStatement = db()->prepare(
        'SELECT pi.product_id, ingredient.id AS component_id,
                ingredient.ingredient_code AS product_code,
                ingredient.ingredient_name AS product_name,
                COALESCE(NULLIF(ingredient.base_unit,""),ingredient.unit) AS unit,
                ingredient.cost,ingredient.preparation_stock_quantity AS stock_quantity,ingredient.item_kind,pi.quantity,
                source.id AS source_id,source.ingredient_code AS source_code,
                source.ingredient_name AS source_name,
                COALESCE(NULLIF(source.base_unit,""),source.unit) AS source_unit,
                source.cost AS source_cost,source.preparation_stock_quantity AS source_stock_quantity,source.item_kind AS source_item_kind,
                COALESCE(recipe_part.input_quantity,ingredient.conversion_input_quantity) conversion_input_quantity,ingredient.conversion_output_quantity
         FROM product_ingredients pi
         INNER JOIN ingredients ingredient
           ON ingredient.id COLLATE utf8mb4_unicode_ci = pi.ingredient_id COLLATE utf8mb4_unicode_ci
         LEFT JOIN ingredient_components recipe_part
           ON recipe_part.parent_ingredient_id COLLATE utf8mb4_unicode_ci = ingredient.id COLLATE utf8mb4_unicode_ci
         LEFT JOIN ingredients source
           ON source.id COLLATE utf8mb4_unicode_ci = COALESCE(recipe_part.component_ingredient_id,ingredient.conversion_source_ingredient_id) COLLATE utf8mb4_unicode_ci
         WHERE pi.store_id = :store_id'
    );
    $componentStatement->execute([
        'store_id' => $storeId,
    ]);

    $componentsByProductId = [];
    foreach ($componentStatement->fetchAll() as $row) {
        $productId = (string) $row['product_id'];
        $componentsByProductId[$productId][] = [
            'id' => $row['source_id'] ? (string) $row['source_id'] : (string) $row['component_id'],
            'productCode' => $row['source_id'] ? (string) $row['source_code'] : (string) $row['product_code'],
            'productName' => $row['source_id'] ? (string) $row['source_name'] : (string) $row['product_name'],
            'unit' => $row['source_id'] ? (string) ($row['source_unit'] ?? '') : (string) ($row['unit'] ?? ''),
            'cost' => $row['source_id']
                ? ($row['source_cost'] !== null ? (float) $row['source_cost'] : 0.0)
                : ($row['cost'] !== null ? (float) $row['cost'] : 0.0),
            'stockQuantity' => $row['source_id']
                ? ($row['source_stock_quantity'] !== null ? (float) $row['source_stock_quantity'] : 0.0)
                : ($row['stock_quantity'] !== null ? (float) $row['stock_quantity'] : 0.0),
            'itemKind' => $row['source_id'] ? (string) ($row['source_item_kind'] ?? 'ingredient') : (string) ($row['item_kind'] ?? 'ingredient'),
            'quantity' => (float) $row['quantity'] * ($row['source_id']
                ? (float) $row['conversion_input_quantity'] / (float) $row['conversion_output_quantity']
                : 1),
        ];
    }

    return [$productsById, $productsByCode, $componentsByProductId];
}

function products_inventory_resolve_consumption_preview(string $storeId, array $salesItems, ?array $catalog = null): array
{
    products_inventory_ensure_schema();

    $normalizedSalesItems = products_inventory_normalize_sales_items($salesItems);

    if ($normalizedSalesItems === []) {
        return [
            'salesItems' => [],
            'items' => [],
            'errors' => [],
            'totalConsumedQuantity' => 0.0,
            'totalConsumedCost' => 0.0,
        ];
    }

    [$productsById, $productsByCode, $componentsByProductId] = $catalog ?? products_inventory_consumption_catalog($storeId);

    $aggregated = [];
    $errors = [];

    $walk = static function (array $product, float $quantity, array $path = []) use (
        &$walk,
        &$aggregated,
        &$errors,
        $componentsByProductId,
        $productsById
    ): void {
        if ($quantity <= 0) {
            return;
        }

        if (in_array($product['id'], $path, true)) {
            $errors[] = sprintf('Phát hiện vòng lặp công thức tại mã %s.', $product['productCode']);
            return;
        }

        $components = $componentsByProductId[$product['id']] ?? [];
        if ($components === []) {
            $errors[] = sprintf('Hàng hoá %s chưa có định mức nguyên liệu.', $product['productCode']);
            return;
        }
        foreach ($components as $component) {
            $ingredientId = $component['id'];
            if (!isset($aggregated[$ingredientId])) {
                $aggregated[$ingredientId] = [
                    'productId' => $ingredientId,
                    'productCode' => $component['productCode'],
                    'productName' => $component['productName'],
                    'unit' => $component['unit'],
                    'quantity' => 0.0,
                    'stockBefore' => (float) $component['stockQuantity'],
                    'costUnit' => (float) $component['cost'],
                    'itemKind' => $component['itemKind'] ?? 'ingredient',
                ];
            }
            $aggregated[$ingredientId]['quantity'] += $quantity * (float) $component['quantity'];
        }
        return;

        if ($components !== []) {
            $nextPath = array_merge($path, [$product['id']]);

            foreach ($components as $component) {
                $childQuantity = $quantity * (float) $component['quantity'];
                $childProduct = $productsById[$component['id']] ?? null;
                if (!$childProduct) {
                    $errors[] = sprintf(
                        'Thiếu hàng hoá thành phần %s trong công thức của %s.',
                        $component['productCode'],
                        $product['productCode']
                    );
                    continue;
                }

                $walk($childProduct, $childQuantity, $nextPath);
            }

            return;
        }

        $productId = $product['id'];
        if (!isset($aggregated[$productId])) {
            $aggregated[$productId] = [
                'productId' => $productId,
                'productCode' => $product['productCode'],
                'productName' => $product['productName'],
                'quantity' => 0.0,
                'stockBefore' => (float) $product['stockQuantity'],
                'costUnit' => (float) $product['cost'],
            ];
        }

        $aggregated[$productId]['quantity'] += $quantity;
    };

    foreach ($normalizedSalesItems as $salesItem) {
        $product = $productsByCode[$salesItem['productCode']] ?? null;
        if (!$product) {
            $errors[] = sprintf('Không tìm thấy hàng hoá %s để trừ kho.', $salesItem['productCode']);
            continue;
        }

        $walk($product, (float) $salesItem['quantity']);
    }

    $items = array_values(
        array_map(
            static function (array $item): array {
                $quantity = round((float) $item['quantity'], 3);
                $stockBefore = round((float) $item['stockBefore'], 3);
                $costUnit = round((float) $item['costUnit'], 2);
                $stockAfter = ($item['itemKind'] ?? 'ingredient') === 'fresh' ? $stockBefore : round($stockBefore - $quantity, 3);

                return [
                    'productId' => $item['productId'],
                    'productCode' => $item['productCode'],
                    'productName' => $item['productName'],
                    'unit' => $item['unit'] ?? '',
                    'quantity' => $quantity,
                    'stockBefore' => $stockBefore,
                    'stockAfter' => $stockAfter,
                    'costUnit' => $costUnit,
                    'lineCost' => round($quantity * $costUnit, 2),
                    'itemKind' => $item['itemKind'] ?? 'ingredient',
                ];
            },
            $aggregated
        )
    );

    usort(
        $items,
        static function (array $left, array $right): int {
            return strcmp($left['productCode'], $right['productCode']);
        }
    );

    return [
        'salesItems' => $normalizedSalesItems,
        'items' => $items,
        'errors' => array_values(array_unique($errors)),
        'totalConsumedQuantity' => round(
            array_reduce(
                $items,
                static function (float $sum, array $item): float {
                    return $sum + (float) $item['quantity'];
                },
                0.0
            ),
            3
        ),
        'totalConsumedCost' => round(
            array_reduce(
                $items,
                static function (float $sum, array $item): float {
                    return $sum + (float) $item['lineCost'];
                },
                0.0
            ),
            2
        ),
    ];
}

function products_inventory_list_consumptions(string $storeId, int $limit = 10): array
{
    products_inventory_ensure_schema();

    $statement = db()->prepare(
        'SELECT *
         FROM inventory_consumptions
         WHERE store_id = :store_id
         ORDER BY created_at DESC
         LIMIT :limit'
    );
    $statement->bindValue(':store_id', $storeId, PDO::PARAM_STR);
    $statement->bindValue(':limit', $limit, PDO::PARAM_INT);
    $statement->execute();

    return array_map(
        static function (array $row): array {
            return [
                'id' => (string) $row['id'],
                'storeId' => (string) $row['store_id'],
                'sourceType' => (string) $row['source_type'],
                'sourceFileName' => (string) $row['source_file_name'],
                'reportStartDate' => $row['report_start_date'] ?: null,
                'reportEndDate' => $row['report_end_date'] ?: null,
                'sourceItemCount' => (int) $row['source_item_count'],
                'appliedItemCount' => (int) $row['applied_item_count'],
                'totalConsumedQuantity' => (float) $row['total_consumed_quantity'],
                'totalConsumedCost' => (float) $row['total_consumed_cost'],
                'note' => $row['note'] !== null ? (string) $row['note'] : '',
                'createdBy' => $row['created_by'] !== null ? (string) $row['created_by'] : '',
                'createdAt' => vn_from_utc($row['created_at']),
            ];
        },
        $statement->fetchAll()
    );
}

function products_inventory_apply_sales_consumption(
    string $storeId,
    string $fileName,
    ?string $startDate,
    ?string $endDate,
    array $salesItems,
    string $createdBy,
    string $note = ''
): array {
    products_inventory_ensure_schema();

    $preview = products_inventory_resolve_consumption_preview($storeId, $salesItems);
    if ($preview['items'] === []) {
        throw new RuntimeException('Không có nguyên liệu hợp lệ để trừ kho.');
    }

    $sourceHash = products_inventory_build_consumption_source_hash(
        $storeId,
        $fileName,
        $startDate,
        $endDate,
        $preview['salesItems']
    );

    $existingStatement = db()->prepare(
        'SELECT id
         FROM inventory_consumptions
         WHERE store_id = :store_id
           AND source_hash = :source_hash
         LIMIT 1'
    );
    $existingStatement->execute([
        'store_id' => $storeId,
        'source_hash' => $sourceHash,
    ]);
    $existingId = $existingStatement->fetchColumn();
    if ($existingId) {
        throw new RuntimeException('Báo cáo này đã được trừ kho trước đó.');
    }

    $consumptionId = uuidv4();
    $insertConsumption = db()->prepare(
        'INSERT INTO inventory_consumptions (
            id, store_id, source_type, source_file_name, source_hash, report_start_date, report_end_date,
            source_item_count, applied_item_count, total_consumed_quantity, total_consumed_cost, note, created_by
         ) VALUES (
            :id, :store_id, "sales_report", :source_file_name, :source_hash, :report_start_date, :report_end_date,
            :source_item_count, :applied_item_count, :total_consumed_quantity, :total_consumed_cost, :note, :created_by
         )'
    );
    $insertConsumptionItem = db()->prepare(
        'INSERT INTO inventory_consumption_items (
            consumption_id, product_id, ingredient_id, product_code, product_name, consumed_quantity, stock_before, stock_after, cost_unit, line_cost
         ) VALUES (
            :consumption_id, NULL, :ingredient_id, :product_code, :product_name, :consumed_quantity, :stock_before, :stock_after, :cost_unit, :line_cost
         )'
    );
    $lockProduct = db()->prepare(
        'SELECT id, preparation_stock_quantity AS stock_quantity, item_kind
         FROM ingredients
         WHERE id = :id
         LIMIT 1
         FOR UPDATE'
    );
    $updatePreparationStock = db()->prepare(
        'UPDATE ingredients
         SET preparation_stock_quantity = :stock,
             updated_at = NOW()
         WHERE id = :id'
    );

    db()->beginTransaction();

    try {
        $insertConsumption->execute([
            'id' => $consumptionId,
            'store_id' => $storeId,
            'source_file_name' => $fileName,
            'source_hash' => $sourceHash,
            'report_start_date' => $startDate ?: null,
            'report_end_date' => $endDate ?: null,
            'source_item_count' => count($preview['salesItems']),
            'applied_item_count' => count($preview['items']),
            'total_consumed_quantity' => $preview['totalConsumedQuantity'],
            'total_consumed_cost' => $preview['totalConsumedCost'],
            'note' => $note,
            'created_by' => $createdBy,
        ]);

        foreach ($preview['items'] as $item) {
            $lockProduct->execute([
                'id' => (string) $item['productId'],
            ]);
            $productRow = $lockProduct->fetch();
            if (!$productRow) {
                throw new RuntimeException(sprintf('Không tìm thấy nguyên liệu %s để cập nhật tồn kho.', $item['productCode']));
            }

            $stockBefore = $productRow['stock_quantity'] !== null ? (float) $productRow['stock_quantity'] : 0.0;
            $isFresh = ($productRow['item_kind'] ?? $item['itemKind'] ?? 'ingredient') === 'fresh';
            $stockAfter = $isFresh ? $stockBefore : round($stockBefore - (float) $item['quantity'], 3);
            if (!$isFresh && $stockAfter < 0) {
                throw new RuntimeException(sprintf('Tồn quầy %s chỉ còn %s.', $item['productCode'], $stockBefore));
            }
            if (!$isFresh) {
                $updatePreparationStock->execute([
                    'id' => (string) $item['productId'],
                    'stock' => $stockAfter,
                ]);
            }

            $insertConsumptionItem->execute([
                'consumption_id' => $consumptionId,
                'ingredient_id' => (string) $item['productId'],
                'product_code' => (string) $item['productCode'],
                'product_name' => (string) $item['productName'],
                'consumed_quantity' => (float) $item['quantity'],
                'stock_before' => round($stockBefore, 3),
                'stock_after' => $stockAfter,
                'cost_unit' => (float) $item['costUnit'],
                'line_cost' => (float) $item['lineCost'],
            ]);
        }

        db()->commit();
    } catch (Throwable $exception) {
        if (db()->inTransaction()) {
            db()->rollBack();
        }

        throw $exception;
    }

    return [
        'id' => $consumptionId,
        'sourceFileName' => $fileName,
        'reportStartDate' => $startDate,
        'reportEndDate' => $endDate,
        'sourceItemCount' => count($preview['salesItems']),
        'appliedItemCount' => count($preview['items']),
        'totalConsumedQuantity' => $preview['totalConsumedQuantity'],
        'totalConsumedCost' => $preview['totalConsumedCost'],
        'createdBy' => $createdBy,
        'createdAt' => (new DateTimeImmutable())->format('Y-m-d H:i:s'),
        'errors' => $preview['errors'],
        'items' => $preview['items'],
    ];
}
