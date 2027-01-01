<?php

declare(strict_types=1);

require_once __DIR__ . '/_lib/bootstrap.php';
require_once __DIR__ . '/_lib/auth.php';
require_once __DIR__ . '/_lib/stores.php';
require_once __DIR__ . '/_lib/takeaway_print_jobs.php';
require_once __DIR__ . '/_lib/realtime.php';
require_once __DIR__ . '/_lib/ingredient_usage.php';
require_once __DIR__ . '/_lib/shift_management.php';
require_once __DIR__ . '/_lib/takeaway_shifts.php';
require_once __DIR__ . '/_lib/shift_closing_reports.php';
require_once __DIR__ . '/_lib/cash_transfers.php';
require_once __DIR__ . '/_lib/revenue_sheet_sync.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$resource = strtolower(trim((string) ($_GET['resource'] ?? '')));
$body = in_array($method, ['POST', 'PUT', 'PATCH'], true) ? read_json_body() : [];
$user = auth_require();

if (($user['role'] ?? '') === 'bartender') {
    $isBarBoardRequest = $resource === 'bar-jobs' && in_array($method, ['GET', 'PATCH'], true);
    $isBarCheckoutRequest =
        ($method === 'GET' && in_array($resource, ['tables', 'surcharges', 'voucher-categories', 'bills', 'live-orders'], true)) ||
        ($method === 'POST' && in_array($resource, ['bills', 'bar-jobs'], true)) ||
        ($method === 'PUT' && $resource === 'live-orders') ||
        ($method === 'DELETE' && $resource === 'live-orders');

    if ($isBarBoardRequest) {
        if (!auth_has_permission($user, 'bar.access')) respond_error('Forbidden', 403);
    } elseif ($isBarCheckoutRequest) {
        if (!auth_has_permission($user, 'bar.checkout')) respond_error('Forbidden', 403);
    } else {
        respond_error('Tài khoản pha chế không được phép thực hiện thao tác này', 403);
    }
} elseif (!auth_has_permission($user, 'bills.access') && !(
    $method === 'GET' && $resource === 'bills'
    && (auth_has_permission($user, 'reports.revenue.view') || auth_has_permission($user, 'reports.products.view'))
)) {
    respond_error('Forbidden', 403);
}

function pos_timestamp($value): ?array
{
    if ($value === null || $value === '') return null;
    $seconds = strtotime((string) $value);
    return $seconds === false ? null : ['seconds' => $seconds, 'nanoseconds' => 0];
}

function pos_bill_timestamp($value): ?array
{
    if ($value === null || $value === '') return null;
    try {
        // Bill and bar ticket DATETIME columns are stored as UTC. Do not interpret their
        // timezone-free values using PHP's Asia/Ho_Chi_Minh timezone.
        $seconds = (new DateTimeImmutable((string) $value, new DateTimeZone('UTC')))->getTimestamp();
        return ['seconds' => $seconds, 'nanoseconds' => 0];
    } catch (Throwable) {
        return null;
    }
}

function pos_bill_mysql_datetime_utc($value): ?string
{
    if ($value === null || $value === '') return null;
    $seconds = strtotime((string) $value);
    return $seconds === false ? null : gmdate('Y-m-d H:i:s', $seconds);
}

function pos_mysql_datetime($value): ?string
{
    if ($value === null || $value === '') return null;
    $seconds = strtotime((string) $value);
    return $seconds === false ? null : date('Y-m-d H:i:s', $seconds);
}

function pos_bool($value, bool $fallback = false): bool
{
    if ($value === null) return $fallback;
    return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $fallback;
}

function pos_limit($value, int $fallback = 100): int
{
    return max(1, min(2000, (int) ($value ?: $fallback)));
}

function pos_offset($value): int
{
    return max(0, (int) ($value ?? 0));
}

function pos_ensure_default_tables(string $storeId): void
{
    if (in_array($storeId, ['farm', 'warehouse'], true)) {
        return;
    }
    $store = stores_find(db(), $storeId);
    if (!$store || !$store['isActive'] || $store['deletedAt'] !== null) return;

    $statement = db()->prepare(
        'INSERT IGNORE INTO cafe_tables (id,store_id,name,area)
         VALUES (:id,:store_id,:name,:area)'
    );

    for ($number = 1; $number <= 100; $number++) {
        $statement->execute([
            'id' => uuidv4(),
            'store_id' => $storeId,
            'name' => 'T' . str_pad((string) $number, 2, '0', STR_PAD_LEFT),
            'area' => '',
        ]);
    }
}

function pos_resolve_store_id(array $user, string $requestedStoreId): string
{
    $requestedStoreId = trim($requestedStoreId);
    if (($user['role'] ?? '') === 'admin') {
        return $requestedStoreId !== '' ? $requestedStoreId : 'cafe';
    }

    $assignedStoreId = trim((string) ($user['storeId'] ?? ''));
    if ($assignedStoreId === '') {
        respond_error('Tài khoản chưa được gán quầy bán hàng', 403);
    }
    if ($requestedStoreId !== '' && $requestedStoreId !== $assignedStoreId) {
        respond_error('Bạn không được phép truy cập dữ liệu của quầy khác', 403);
    }

    return $assignedStoreId;
}

function pos_assert_record_store(string $table, string $id, array $user, string $storeId): void
{
    if (($user['role'] ?? '') === 'admin') return;

    $allowedTables = [
        'surcharges', 'bills', 'cash_vouchers', 'cashier_shifts',
        'kitchen_print_jobs', 'bar_print_jobs',
    ];
    if (!in_array($table, $allowedTables, true)) {
        throw new InvalidArgumentException('Invalid POS table');
    }

    $statement = db()->prepare("SELECT store_id FROM {$table} WHERE id=:id LIMIT 1");
    $statement->execute(['id' => $id]);
    $recordStoreId = $statement->fetchColumn();
    if ($recordStoreId !== false && (string) $recordStoreId !== $storeId) {
        respond_error('Bạn không được phép thao tác dữ liệu của quầy khác', 403);
    }
}

function pos_default_bill_prefix(string $storeId): string
{
    $prefixes = [
        'cafe' => 'CF',
        'restaurant' => 'BEP',
        'bakery' => 'BANH',
        'farm' => 'FARM',
    ];
    if (isset($prefixes[$storeId])) return $prefixes[$storeId];

    $fallback = substr((string) preg_replace('/[^A-Z0-9]/', '', strtoupper($storeId)), 0, 8);
    return $fallback !== '' ? $fallback : 'BILL';
}

function pos_ensure_bill_sequences_table(): void
{
    db()->exec(
        'CREATE TABLE IF NOT EXISTS bill_sequences (
            store_id VARCHAR(32) PRIMARY KEY,
            prefix VARCHAR(16) NOT NULL,
            last_number BIGINT UNSIGNED NOT NULL DEFAULT 0,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_bill_sequences_prefix (prefix),
            CONSTRAINT fk_bill_sequences_store FOREIGN KEY (store_id) REFERENCES stores(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
}

function pos_ensure_voucher_categories_table(): void
{
    db()->exec(
        'CREATE TABLE IF NOT EXISTS cash_voucher_categories (
            id BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT,
            store_id VARCHAR(32) NOT NULL,
            voucher_type ENUM(\'income\', \'expense\') NOT NULL,
            name VARCHAR(255) NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            last_used_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_voucher_category (store_id, voucher_type, name),
            KEY idx_voucher_categories_store_type (store_id, voucher_type),
            CONSTRAINT fk_voucher_categories_store FOREIGN KEY (store_id) REFERENCES stores(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
}

function pos_ensure_voucher_cancellation_columns(): void
{
    auth_ensure_column('cash_vouchers', 'cancelled_at', 'DATETIME NULL AFTER cashier_name');
    auth_ensure_column('cash_vouchers', 'cancelled_by', 'VARCHAR(64) NULL AFTER cancelled_at');
    auth_ensure_column('cash_vouchers', 'cancellation_reason', 'VARCHAR(500) NULL AFTER cancelled_by');
}

function pos_ensure_voucher_inventory_receipt_column(): void
{
    auth_ensure_column('cash_vouchers', 'inventory_receipt_id', 'VARCHAR(64) NULL AFTER cashier_name');
    $statement = db()->prepare(
        'SELECT 1 FROM information_schema.statistics
         WHERE table_schema=DATABASE() AND table_name="cash_vouchers"
           AND index_name="idx_cash_vouchers_inventory_receipt" LIMIT 1'
    );
    $statement->execute();
    if (!$statement->fetchColumn()) {
        db()->exec('CREATE INDEX idx_cash_vouchers_inventory_receipt ON cash_vouchers (inventory_receipt_id)');
    }
}

function pos_voucher_evidence_images(array $receiptIds): array
{
    $receiptIds = array_values(array_unique(array_filter(array_map('strval', $receiptIds))));
    if ($receiptIds === []) return [];
    $placeholders = implode(',', array_fill(0, count($receiptIds), '?'));
    $statement = db()->prepare(
        "SELECT id,receipt_id,captured_at,location_address
         FROM inventory_receipt_images WHERE receipt_id IN ($placeholders) ORDER BY created_at"
    );
    $statement->execute($receiptIds);
    $grouped = [];
    foreach ($statement->fetchAll() as $row) {
        $imageId = (string) $row['id'];
        $grouped[(string) $row['receipt_id']][] = [
            'id' => $imageId,
            'url' => '/api/inventory-receipt-images.php?id=' . rawurlencode($imageId),
            'thumbnailUrl' => '/api/inventory-receipt-images.php?id=' . rawurlencode($imageId) . '&size=thumbnail',
            'capturedAt' => (string) $row['captured_at'],
            'locationAddress' => $row['location_address'] ?: null,
        ];
    }
    return $grouped;
}

function pos_ensure_shift_device_columns(): void
{
    auth_ensure_column('cashier_shifts', 'opened_by_device_id', 'VARCHAR(100) NULL AFTER open_note');
    auth_ensure_column('cashier_shifts', 'opened_by_device_name', 'VARCHAR(255) NULL AFTER opened_by_device_id');
}

function pos_ensure_bill_order_source_column(): void
{
    auth_ensure_column('bills', 'order_source', "ENUM('pos','bar') NOT NULL DEFAULT 'pos' AFTER cashier_name");
}

function pos_ensure_bill_discount_columns(): void
{
    auth_ensure_column('bills', 'discount_type', "ENUM('percent','fixed') NULL AFTER surcharge_total");
    auth_ensure_column('bills', 'discount_value', 'DECIMAL(15,2) NULL AFTER discount_type');
    auth_ensure_column('bills', 'discount_amount', 'DECIMAL(15,2) NOT NULL DEFAULT 0 AFTER discount_value');
}

function pos_ensure_bill_checkout_request_column(): void
{
    auth_ensure_column('bills', 'checkout_request_id', 'VARCHAR(100) NULL AFTER order_source');

    $statement = db()->prepare(
        'SELECT INDEX_NAME FROM information_schema.statistics
         WHERE table_schema = DATABASE() AND table_name = :table_name AND index_name = :index_name
         LIMIT 1'
    );
    $statement->execute([
        'table_name' => 'bills',
        'index_name' => 'uniq_bills_store_checkout_request',
    ]);
    if (!$statement->fetch()) {
        db()->exec(
            'ALTER TABLE bills ADD UNIQUE INDEX uniq_bills_store_checkout_request (store_id, checkout_request_id)'
        );
    }
}

function pos_find_bill_by_checkout_request(string $storeId, string $checkoutRequestId): ?string
{
    if ($checkoutRequestId === '') return null;
    $statement = db()->prepare(
        'SELECT id FROM bills WHERE store_id=:store_id AND checkout_request_id=:checkout_request_id LIMIT 1'
    );
    $statement->execute([
        'store_id' => $storeId,
        'checkout_request_id' => $checkoutRequestId,
    ]);
    $id = $statement->fetchColumn();
    return $id === false ? null : (string) $id;
}

function pos_ensure_bar_workflow_columns(): void
{
    $columnStatement = db()->prepare(
        'SELECT COLUMN_NAME FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = :table_name AND column_name = :column_name LIMIT 1'
    );
    $columnStatement->execute(['table_name' => 'bar_print_jobs', 'column_name' => 'workflow_status']);
    $isFirstMigration = !$columnStatement->fetch();

    auth_ensure_column('bar_print_jobs', 'workflow_status', "VARCHAR(20) NOT NULL DEFAULT 'new' AFTER status");
    auth_ensure_column('bar_print_jobs', 'workflow_updated_at', 'DATETIME NULL AFTER workflow_status');
    auth_ensure_column('bar_print_jobs', 'collected_at', 'DATETIME NULL AFTER workflow_updated_at');

    if ($isFirstMigration) {
        db()->exec(
            "UPDATE bar_print_jobs
             SET workflow_status='collected', workflow_updated_at=COALESCE(printed_at, created_at), collected_at=COALESCE(printed_at, created_at)
             WHERE status='printed'"
        );
    }
}

function pos_ensure_category_preparation_print_column(): void
{
    auth_ensure_column(
        'categories',
        'is_preparation_print_enabled',
        'TINYINT(1) NOT NULL DEFAULT 1 AFTER is_hidden'
    );
}

function pos_ensure_cup_snapshot_columns(): void
{
    pos_ensure_category_preparation_print_column();
    auth_ensure_column(
        'categories',
        'counts_as_cup',
        'TINYINT(1) NULL DEFAULT NULL AFTER is_preparation_print_enabled'
    );
    auth_ensure_column(
        'bill_items',
        'counts_as_cup',
        'TINYINT(1) NULL DEFAULT NULL AFTER surcharge_total'
    );
}

/** @param array<int, mixed> $items */
function pos_filter_preparation_print_items(string $storeId, array $items): array
{
    $menuIds = [];
    foreach ($items as $item) {
        if (!is_array($item)) continue;
        $menuId = trim((string) ($item['menuId'] ?? ''));
        if ($menuId !== '') $menuIds[strtolower($menuId)] = $menuId;
    }
    if ($menuIds === []) return [];

    $values = array_values($menuIds);
    $placeholders = implode(',', array_fill(0, count($values), '?'));
    $statement = db()->prepare(
        "SELECT p.product_code
         FROM products p
         INNER JOIN categories c ON c.id = p.category_id
         WHERE p.store_id = ?
           AND p.product_code IN ({$placeholders})
           AND c.is_preparation_print_enabled = 0"
    );
    $statement->execute(array_merge([$storeId], $values));
    $disabledCodes = [];
    foreach ($statement->fetchAll() as $row) {
        $disabledCodes[strtolower((string) $row['product_code'])] = true;
    }

    return array_values(array_filter(
        $items,
        static function ($item) use ($disabledCodes): bool {
            if (!is_array($item)) return false;
            $menuId = strtolower(trim((string) ($item['menuId'] ?? '')));
            return $menuId !== '' && !isset($disabledCodes[$menuId]);
        }
    ));
}

function pos_shift_payload(array $row): array
{
    $cycle = array_key_exists('cycle_id', $row)
        ? ($row['cycle_id'] === null ? null : $row)
        : takeaway_shift_info(db(), (string)$row['id']);
    return [
        'id' => (string) $row['id'],
        'storeId' => (string) $row['store_id'],
        'cashierUid' => (string) $row['cashier_uid'],
        'cashierName' => (string) $row['cashier_name'],
        'shiftType' => $cycle && $cycle['shift_number'] <= 3
            ? 'shift_' . $cycle['shift_number'] : (string) $row['shift_type'],
        'status' => (string) $row['status'],
        'openingCash' => (float) $row['opening_cash'],
        'openNote' => $row['open_note'] ?: '',
        'openedByDeviceId' => $row['opened_by_device_id'] ?: '',
        'openedByDeviceName' => $row['opened_by_device_name'] ?: '',
        'openedAt' => pos_timestamp($row['opened_at']),
        'isPreviousDay' => !$cycle && shift_is_previous_day((string)$row['opened_at']),
        'businessCycleId' => $cycle['cycle_id'] ?? null,
        'businessDate' => $cycle['business_date'] ?? null,
        'shiftNumber' => $cycle['shift_number'] ?? null,
        'isFinalShift' => (bool)($cycle['is_final'] ?? false),
        'cycleShiftCount' => $cycle['shift_count'] ?? null,
        'closedAt' => pos_timestamp($row['closed_at']),
        'closingCash' => $row['closing_cash'] !== null ? (float) $row['closing_cash'] : null,
        'expectedClosingCash' => $row['expected_closing_cash'] !== null ? (float) $row['expected_closing_cash'] : null,
        'cashSales' => (float) ($row['cash_sales'] ?? 0),
        'transferSales' => (float) ($row['transfer_sales'] ?? 0),
        'totalSales' => (float) ($row['total_sales'] ?? 0),
        'completedBills' => (int) ($row['completed_bills'] ?? 0),
        'cancelledBills' => (int) ($row['cancelled_bills'] ?? 0),
        'cancelledAmount' => (float) ($row['cancelled_amount'] ?? 0),
    ];
}

function pos_remember_voucher_category(string $storeId, string $type, string $name): void
{
    $name = trim($name);
    if ($name === '') return;
    db()->prepare(
        'INSERT INTO cash_voucher_categories (store_id,voucher_type,name)
         VALUES (:store_id,:voucher_type,:name)
         ON DUPLICATE KEY UPDATE last_used_at=NOW()'
    )->execute([
        'store_id' => $storeId,
        'voucher_type' => $type === 'expense' ? 'expense' : 'income',
        'name' => $name,
    ]);
}

function pos_next_bill_id(string $storeId): string
{
    $defaultPrefix = pos_default_bill_prefix($storeId);
    db()->prepare(
        'INSERT IGNORE INTO bill_sequences (store_id,prefix,last_number)
         VALUES (:store_id,:prefix,0)'
    )->execute(['store_id' => $storeId, 'prefix' => $defaultPrefix]);

    $statement = db()->prepare('SELECT prefix,last_number FROM bill_sequences WHERE store_id=:store_id FOR UPDATE');
    $statement->execute(['store_id' => $storeId]);
    $sequence = $statement->fetch();
    if (!$sequence) throw new RuntimeException('Cannot initialize bill sequence');

    $prefix = (string) $sequence['prefix'];
    $nextNumber = (int) $sequence['last_number'] + 1;
    $exists = db()->prepare('SELECT 1 FROM bills WHERE id=:id LIMIT 1');
    do {
        $billId = $prefix . str_pad((string) $nextNumber, 7, '0', STR_PAD_LEFT);
        $exists->execute(['id' => $billId]);
        if (!$exists->fetchColumn()) break;
        $nextNumber++;
    } while (true);

    db()->prepare('UPDATE bill_sequences SET last_number=:last_number WHERE store_id=:store_id')->execute([
        'last_number' => $nextNumber,
        'store_id' => $storeId,
    ]);
    return $billId;
}

function pos_polling_response(array $items): void
{
    respond_ok(['items' => $items, 'polledAt' => time()]);
}

function pos_bill_items(array $billIds): array
{
    if ($billIds === []) return [];
    $placeholders = implode(',', array_fill(0, count($billIds), '?'));
    $statement = db()->prepare(
        "SELECT bill_id, menu_id, name, price, quantity, line_total, note,
                base_price, surcharge_per_unit, surcharge_total, counts_as_cup
         FROM bill_items WHERE bill_id IN ($placeholders) ORDER BY id"
    );
    $statement->execute($billIds);
    $grouped = [];
    foreach ($statement->fetchAll() as $row) {
        $grouped[(string) $row['bill_id']][] = [
            'menuId' => (string) $row['menu_id'],
            'name' => (string) $row['name'],
            'price' => (float) $row['price'],
            'quantity' => (float) $row['quantity'],
            'lineTotal' => (float) $row['line_total'],
            'note' => $row['note'] ?: '',
            'basePrice' => $row['base_price'] !== null ? (float) $row['base_price'] : null,
            'surchargePerUnit' => $row['surcharge_per_unit'] !== null ? (float) $row['surcharge_per_unit'] : null,
            'surchargeTotal' => $row['surcharge_total'] !== null ? (float) $row['surcharge_total'] : null,
            'countsAsCup' => $row['counts_as_cup'] !== null ? (bool) $row['counts_as_cup'] : null,
        ];
    }
    return $grouped;
}

function pos_bill_surcharges(array $billIds): array
{
    if ($billIds === []) return [];
    $placeholders = implode(',', array_fill(0, count($billIds), '?'));
    $statement = db()->prepare(
        "SELECT bill_id, surcharge_ref_id, name, surcharge_type, value, amount
         FROM bill_surcharges WHERE bill_id IN ($placeholders) ORDER BY id"
    );
    $statement->execute($billIds);
    $grouped = [];
    foreach ($statement->fetchAll() as $row) {
        $grouped[(string) $row['bill_id']][] = [
            'id' => $row['surcharge_ref_id'] ?: '',
            'name' => (string) $row['name'],
            'type' => (string) $row['surcharge_type'],
            'value' => (float) $row['value'],
            'amount' => (float) $row['amount'],
        ];
    }
    return $grouped;
}

function pos_map_bills(array $rows): array
{
    $ids = array_map(static fn(array $row): string => (string) $row['id'], $rows);
    $items = pos_bill_items($ids);
    $surcharges = pos_bill_surcharges($ids);
    return array_map(static function (array $row) use ($items, $surcharges): array {
        $id = (string) $row['id'];
        return [
            'id' => $id,
            'storeId' => (string) $row['store_id'],
            'tableNumber' => (string) $row['table_number'],
            'note' => $row['note'] ?: '',
            'total' => (float) $row['total'],
            'items' => $items[$id] ?? [],
            'subtotalBeforeSurcharge' => $row['subtotal_before_surcharge'] !== null ? (float) $row['subtotal_before_surcharge'] : null,
            'surchargeTotal' => $row['surcharge_total'] !== null ? (float) $row['surcharge_total'] : null,
            'appliedSurcharges' => $surcharges[$id] ?? [],
            'discountType' => in_array(($row['discount_type'] ?? null), ['percent', 'fixed'], true) ? (string) $row['discount_type'] : null,
            'discountValue' => $row['discount_value'] !== null ? (float) $row['discount_value'] : null,
            'discountAmount' => isset($row['discount_amount']) ? (float) $row['discount_amount'] : 0,
            'status' => (string) $row['status'],
            'paymentMethod' => (string) $row['payment_method'],
            'cashReceived' => $row['cash_received'] !== null ? (float) $row['cash_received'] : null,
            'changeAmount' => $row['change_amount'] !== null ? (float) $row['change_amount'] : null,
            'shiftId' => $row['shift_id'] ?: '',
            'cashierId' => $row['cashier_id'] ?: '',
            'cashierName' => $row['cashier_name'] ?: '',
            'orderSource' => ($row['order_source'] ?? 'pos') === 'bar' ? 'bar' : 'pos',
            'createdAt' => pos_bill_timestamp($row['created_at']),
            'cancelledAt' => pos_bill_timestamp($row['cancelled_at']),
            'cancelledBy' => $row['cancelled_by'] ?: '',
        ];
    }, $rows);
}

function pos_replace_bill_children(string $billId, string $storeId, array $items, array $surcharges): void
{
    $menuIds = [];
    foreach ($items as $item) {
        if (!is_array($item)) continue;
        $menuId = trim((string) ($item['menuId'] ?? ''));
        if ($menuId !== '') $menuIds[strtolower($menuId)] = $menuId;
    }

    $cupFlags = [];
    if ($menuIds !== []) {
        $values = array_values($menuIds);
        $placeholders = implode(',', array_fill(0, count($values), '?'));
        $cupStatement = db()->prepare(
            "SELECT p.product_code, c.counts_as_cup
             FROM products p
             LEFT JOIN categories c ON c.id = p.category_id
             WHERE p.store_id = ? AND p.product_code IN ({$placeholders})"
        );
        $cupStatement->execute(array_merge([$storeId], $values));
        foreach ($cupStatement->fetchAll() as $row) {
            $cupFlags[strtolower((string) $row['product_code'])] = $row['counts_as_cup'] !== null
                ? ((bool) $row['counts_as_cup'] ? 1 : 0)
                : null;
        }
    }

    db()->prepare('DELETE FROM bill_items WHERE bill_id=:id')->execute(['id' => $billId]);
    $itemStatement = db()->prepare(
        'INSERT INTO bill_items
         (bill_id,menu_id,name,price,quantity,line_total,note,base_price,surcharge_per_unit,surcharge_total,counts_as_cup)
         VALUES (:bill_id,:menu_id,:name,:price,:quantity,:line_total,:note,:base_price,:surcharge_per_unit,:surcharge_total,:counts_as_cup)'
    );
    foreach ($items as $item) {
        $menuId = trim((string) ($item['menuId'] ?? ''));
        $itemStatement->execute([
            'bill_id' => $billId,
            'menu_id' => $menuId,
            'name' => trim((string) ($item['name'] ?? '')),
            'price' => (float) ($item['price'] ?? 0),
            'quantity' => (float) ($item['quantity'] ?? 0),
            'line_total' => (float) ($item['lineTotal'] ?? 0),
            'note' => trim((string) ($item['note'] ?? '')),
            'base_price' => isset($item['basePrice']) ? (float) $item['basePrice'] : null,
            'surcharge_per_unit' => isset($item['surchargePerUnit']) ? (float) $item['surchargePerUnit'] : null,
            'surcharge_total' => isset($item['surchargeTotal']) ? (float) $item['surchargeTotal'] : null,
            'counts_as_cup' => $cupFlags[strtolower($menuId)] ?? null,
        ]);
    }

    db()->prepare('DELETE FROM bill_surcharges WHERE bill_id=:id')->execute(['id' => $billId]);
    $surchargeStatement = db()->prepare(
        'INSERT INTO bill_surcharges
         (bill_id,surcharge_ref_id,name,surcharge_type,value,amount)
         VALUES (:bill_id,:ref_id,:name,:type,:value,:amount)'
    );
    foreach ($surcharges as $surcharge) {
        $surchargeStatement->execute([
            'bill_id' => $billId,
            'ref_id' => trim((string) ($surcharge['id'] ?? '')) ?: null,
            'name' => trim((string) ($surcharge['name'] ?? '')),
            'type' => ($surcharge['type'] ?? '') === 'fixed' ? 'fixed' : 'percent',
            'value' => (float) ($surcharge['value'] ?? 0),
            'amount' => (float) ($surcharge['amount'] ?? 0),
        ]);
    }
}

function pos_job_items(string $table, array $jobIds): array
{
    if ($jobIds === []) return [];
    $placeholders = implode(',', array_fill(0, count($jobIds), '?'));
    $statement = db()->prepare("SELECT job_id,menu_id,name,quantity,note FROM {$table} WHERE job_id IN ($placeholders) ORDER BY id");
    $statement->execute($jobIds);
    $grouped = [];
    foreach ($statement->fetchAll() as $row) {
        $grouped[(string) $row['job_id']][] = [
            'menuId' => (string) $row['menu_id'],
            'name' => (string) $row['name'],
            'price' => 0,
            'quantity' => (float) $row['quantity'],
            'note' => $row['note'] ?: '',
        ];
    }
    return $grouped;
}

pos_ensure_bill_sequences_table();
pos_ensure_voucher_categories_table();
pos_ensure_voucher_cancellation_columns();
pos_ensure_voucher_inventory_receipt_column();
cash_transfers_ensure_schema(db());
pos_ensure_shift_device_columns();
takeaway_shifts_schema(db());
$requestedStoreId = trim((string) ($_GET['storeId'] ?? ($body['storeId'] ?? '')));
$posStoreId = pos_resolve_store_id($user, $requestedStoreId);
try {
    if ($method !== 'GET') stores_require_available(db(), $posStoreId);
} catch (DomainException $e) { respond_error($e->getMessage(), $e->getCode()); }
$_GET['storeId'] = $posStoreId;
$body['storeId'] = $posStoreId;
if ($resource === 'bills') pos_ensure_bill_order_source_column();
if ($resource === 'bills') pos_ensure_bill_discount_columns();
if ($resource === 'bills') pos_ensure_bill_checkout_request_column();
if ($resource === 'bills') pos_ensure_cup_snapshot_columns();
if ($resource === 'bills' && in_array($method, ['POST', 'PATCH'], true)) {
    require_once __DIR__ . '/_lib/products_inventory.php';
    products_inventory_ensure_schema();
    ingredient_usage_ensure_schema();
}
if ($resource === 'bills' && $method === 'DELETE') ingredient_usage_ensure_schema();
if ($method === 'POST' && in_array($resource, ['kitchen-jobs', 'bar-jobs'], true)) {
    pos_ensure_category_preparation_print_column();
}

if (in_array($resource, ['shift-management', 'shift-review', 'unassigned-bills'], true)) {
    require __DIR__ . '/_lib/shift_management_routes.php';
}

function pos_validate_shift_for_write(array $body, array $user, string $storeId): void
{
    $id = trim((string)($body['shiftId'] ?? ''));
    if ($id === '') {
        if (($user['role'] ?? '') === 'user' && (
            in_array($storeId, ['cafe','restaurant','bakery'], true)
            || !empty(stores_find(db(), $storeId)['isTakeAway'])
        )) {
            respond_error('Vui lòng mở ca trước khi ghi hóa đơn hoặc phiếu thu/chi.', 409);
        }
        return;
    }
    try {
        $shift = shift_management_find(db(), $storeId, $id, true);
        shift_validate_active_use($shift, $user, ($body['previousDayConfirmedFor'] ?? '') === date('Y-m-d'));
    } catch (ShiftManagementError $error) {
        respond_error($error->getMessage(), $error->status);
    }
}

if ($method === 'GET' && $resource === 'tables') {
    $storeId = trim((string) ($_GET['storeId'] ?? 'cafe'));
    pos_ensure_default_tables($storeId);
    $statement = db()->prepare('SELECT id,store_id,name,area,created_at FROM cafe_tables WHERE store_id=:store_id ORDER BY name');
    $statement->execute(['store_id' => $storeId]);
    pos_polling_response(array_map(static fn(array $row): array => [
        'id' => (string) $row['id'], 'storeId' => (string) $row['store_id'],
        'name' => (string) $row['name'], 'area' => $row['area'] ?: '', 'active' => true,
        'order' => pos_bill_timestamp($row['created_at'])['seconds'] ?? 0,
    ], $statement->fetchAll()));
}

if ($method === 'POST' && $resource === 'tables') {
    if (($user['role'] ?? '') !== 'admin') {
        respond_error('Chỉ quản trị viên được thêm bàn mới', 403);
    }
    $id = uuidv4();
    db()->prepare('INSERT INTO cafe_tables (id,store_id,name,area) VALUES (:id,:store_id,:name,:area)')->execute([
        'id' => $id, 'store_id' => trim((string) ($body['storeId'] ?? 'cafe')),
        'name' => trim((string) ($body['name'] ?? '')), 'area' => trim((string) ($body['area'] ?? '')),
    ]);
    realtime_publish($posStoreId, 'tables-updated', ['id' => $id, 'action' => 'created']);
    respond_ok(['id' => $id], 201);
}

if ($method === 'GET' && $resource === 'surcharges') {
    $statement = db()->prepare('SELECT * FROM surcharges WHERE store_id=:store_id ORDER BY created_at,name');
    $statement->execute(['store_id' => trim((string) ($_GET['storeId'] ?? 'cafe'))]);
    pos_polling_response(array_map(static fn(array $row): array => [
        'id' => (string) $row['id'], 'storeId' => (string) $row['store_id'], 'name' => (string) $row['name'],
        'type' => (string) $row['surcharge_type'], 'value' => (float) $row['value'], 'isEnabled' => (bool) $row['is_enabled'],
        'createdAt' => pos_bill_timestamp($row['created_at']), 'updatedAt' => pos_bill_timestamp($row['updated_at']),
    ], $statement->fetchAll()));
}

if ($method === 'POST' && $resource === 'surcharges') {
    $id = uuidv4();
    db()->prepare('INSERT INTO surcharges (id,store_id,name,surcharge_type,value,is_enabled) VALUES (:id,:store_id,:name,:type,:value,:enabled)')->execute([
        'id' => $id, 'store_id' => trim((string) ($body['storeId'] ?? 'cafe')), 'name' => trim((string) ($body['name'] ?? '')),
        'type' => ($body['type'] ?? '') === 'fixed' ? 'fixed' : 'percent', 'value' => (float) ($body['value'] ?? 0),
        'enabled' => pos_bool($body['isEnabled'] ?? true, true) ? 1 : 0,
    ]);
    realtime_publish($posStoreId, 'surcharges-updated', ['id' => $id, 'action' => 'created']);
    respond_ok(['id' => $id], 201);
}

if ($method === 'PATCH' && $resource === 'surcharges') {
    $id = trim((string) ($body['id'] ?? ''));
    pos_assert_record_store('surcharges', $id, $user, $posStoreId);
    $fields = []; $params = ['id' => $id];
    foreach (['name' => 'name', 'value' => 'value'] as $key => $column) if (array_key_exists($key, $body)) { $fields[] = "$column=:$key"; $params[$key] = $body[$key]; }
    if (array_key_exists('type', $body)) { $fields[] = 'surcharge_type=:type'; $params['type'] = $body['type'] === 'fixed' ? 'fixed' : 'percent'; }
    if (array_key_exists('isEnabled', $body)) { $fields[] = 'is_enabled=:enabled'; $params['enabled'] = pos_bool($body['isEnabled']) ? 1 : 0; }
    if ($fields !== []) db()->prepare('UPDATE surcharges SET ' . implode(',', $fields) . ' WHERE id=:id')->execute($params);
    realtime_publish($posStoreId, 'surcharges-updated', ['id' => $id, 'action' => 'updated']);
    respond_ok(['updated' => true]);
}

if ($method === 'DELETE' && $resource === 'surcharges') {
    $id = trim((string) ($_GET['id'] ?? ''));
    pos_assert_record_store('surcharges', $id, $user, $posStoreId);
    db()->prepare('DELETE FROM surcharges WHERE id=:id')->execute(['id' => $id]);
    realtime_publish($posStoreId, 'surcharges-updated', ['id' => $id, 'action' => 'deleted']);
    respond_ok(['deleted' => true]);
}

if ($method === 'GET' && $resource === 'bills') {
    $where = ['store_id=:store_id'];
    $params = ['store_id' => $posStoreId];
    if (($user['role'] ?? '') === 'bartender') $where[] = "order_source='bar'";
    $requestedBillStatus = strtolower(trim((string)($_GET['status'] ?? '')));
    if ($requestedBillStatus === 'cancelled') {
        if (!auth_has_permission($user, 'bills.cancelled.view')) {
            respond_error('Tài khoản chưa được phân quyền xem hóa đơn đã hủy', 403);
        }
        $where[] = "status='cancelled'";
    } elseif (
        $requestedBillStatus === 'active'
        || !pos_bool($_GET['includeCancelled'] ?? false)
        || (
            !auth_has_permission($user, 'bills.cancelled.view')
            && empty($_GET['shiftId'])
            && empty($_GET['shiftIds'])
        )
    ) {
        $where[] = "status<>'cancelled'";
    }
    if (pos_bool($_GET['unassignedOnly'] ?? false)) $where[] = "(shift_id IS NULL OR shift_id='')";
    if (!empty($_GET['shiftId'])) { $where[] = 'shift_id=:shift_id'; $params['shift_id'] = trim((string) $_GET['shiftId']); }
    if (!empty($_GET['shiftIds'])) {
        $shiftIds = array_values(array_filter(array_unique(array_map('trim', explode(',', (string) $_GET['shiftIds'])))));
        if ($shiftIds !== []) {
            $placeholders = [];
            foreach ($shiftIds as $index => $shiftId) { $key = 'shift_id_' . $index; $placeholders[] = ':' . $key; $params[$key] = $shiftId; }
            $where[] = 'shift_id IN (' . implode(',', $placeholders) . ')';
        }
    }
    $businessDates=($_GET['dateBasis'] ?? '')==='business' && !empty(stores_find(db(),$posStoreId)['isTakeAway']);
    if ($businessDates) takeaway_shifts_schema(db());
    $dateColumn=$businessDates?takeaway_business_date_sql('bills','created_at',db()):'created_at';
    if (!empty($_GET['startDate'])) { $where[] = "$dateColumn>=:start_date"; $params['start_date'] = $businessDates ? substr(pos_mysql_datetime($_GET['startDate']),0,10) : pos_bill_mysql_datetime_utc($_GET['startDate']); }
    if (!empty($_GET['endDate'])) { $where[] = "$dateColumn<=:end_date"; $params['end_date'] = $businessDates ? substr(pos_mysql_datetime($_GET['endDate']),0,10) : pos_bill_mysql_datetime_utc($_GET['endDate']); }
    $limit = pos_limit($_GET['limit'] ?? 100);
    $offset = pos_offset($_GET['offset'] ?? 0);
    $statement = db()->prepare('SELECT * FROM bills WHERE ' . implode(' AND ', $where) . " ORDER BY created_at DESC, id DESC LIMIT $limit OFFSET $offset");
    $statement->execute($params);
    pos_polling_response(pos_map_bills($statement->fetchAll()));
}

if ($method === 'POST' && $resource === 'bills') {
    $checkoutStore=stores_find(db(),$posStoreId);
    $takeawayQueueStore=!empty($checkoutStore['isTakeAway']);
    if($takeawayQueueStore) takeaway_print_ensure_schema(db());
    if (($user['role'] ?? '') === 'bartender' && !auth_has_permission($user, 'bar.checkout')) {
        respond_error('Tài khoản pha chế chưa được cấp quyền bấm bill', 403);
    }
    $checkoutRequestId = trim((string) ($body['checkoutRequestId'] ?? ''));
    if ($checkoutRequestId !== '' && !preg_match('/^[A-Za-z0-9_-]{16,100}$/', $checkoutRequestId)) {
        respond_error('Mã yêu cầu thanh toán không hợp lệ', 422);
    }
    $existingBillId = pos_find_bill_by_checkout_request($posStoreId, $checkoutRequestId);
    if ($existingBillId !== null) {
        respond_ok(['id' => $existingBillId, 'idempotent' => true, 'printQueued'=>$takeawayQueueStore && takeaway_print_has_receipt(db(),$posStoreId,$existingBillId)], 200);
    }

    $billItems = is_array($body['items'] ?? null) ? $body['items'] : [];
    db()->beginTransaction();
    try {
        pos_validate_shift_for_write($body, $user, $posStoreId);
        if (array_filter($billItems, static fn($item) => isset($item['giftForMenuId']))) {
            disco_gifts_validate_bill(db(), stores_find(db(), $posStoreId, true) ?? [], $billItems);
        }
        $id = pos_next_bill_id($posStoreId);
        db()->prepare(
            'INSERT INTO bills (id,store_id,table_number,note,total,subtotal_before_surcharge,surcharge_total,discount_type,discount_value,discount_amount,status,payment_method,cash_received,change_amount,shift_id,cashier_id,cashier_name,order_source,checkout_request_id)
             VALUES (:id,:store_id,:table_number,:note,:total,:subtotal,:surcharge_total,:discount_type,:discount_value,:discount_amount,:status,:payment_method,:cash_received,:change_amount,:shift_id,:cashier_id,:cashier_name,:order_source,:checkout_request_id)'
        )->execute([
            'id' => $id, 'store_id' => trim((string) ($body['storeId'] ?? 'cafe')), 'table_number' => trim((string) ($body['tableNumber'] ?? '')),
            'note' => trim((string) ($body['note'] ?? '')), 'total' => (float) ($body['total'] ?? 0),
            'subtotal' => isset($body['subtotalBeforeSurcharge']) ? (float) $body['subtotalBeforeSurcharge'] : null,
            'surcharge_total' => isset($body['surchargeTotal']) ? (float) $body['surchargeTotal'] : null,
            'discount_type' => in_array(($body['discountType'] ?? null), ['percent', 'fixed'], true) ? $body['discountType'] : null,
            'discount_value' => isset($body['discountValue']) ? max(0, (float) $body['discountValue']) : null,
            'discount_amount' => isset($body['discountAmount']) ? max(0, (float) $body['discountAmount']) : 0,
            'status' => ($body['status'] ?? '') === 'cancelled' ? 'cancelled' : 'completed',
            'payment_method' => ($body['paymentMethod'] ?? '') === 'transfer' ? 'transfer' : 'cash',
            'cash_received' => isset($body['cashReceived']) ? (float) $body['cashReceived'] : null,
            'change_amount' => isset($body['changeAmount']) ? (float) $body['changeAmount'] : null,
            'shift_id' => trim((string) ($body['shiftId'] ?? '')) ?: null, 'cashier_id' => trim((string) ($body['cashierId'] ?? '')) ?: null,
            'cashier_name' => trim((string) ($body['cashierName'] ?? '')) ?: null,
            'order_source' => ($user['role'] ?? '') === 'bartender' ? 'bar' : 'pos',
            'checkout_request_id' => $checkoutRequestId !== '' ? $checkoutRequestId : null,
        ]);
        pos_replace_bill_children($id, $posStoreId, $billItems, is_array($body['appliedSurcharges'] ?? null) ? $body['appliedSurcharges'] : []);
        ingredient_usage_capture_bill($posStoreId, $id, ingredient_usage_recipe_resolver());
        $printQueued=false;
        if($takeawayQueueStore && !empty($checkoutStore['takeawayPrintingEnabled'])) {
            $savedBillQuery=db()->prepare('SELECT * FROM bills WHERE id=? AND store_id=?');
            $savedBillQuery->execute([$id,$posStoreId]);
            $savedBill=pos_map_bills($savedBillQuery->fetchAll())[0];
            $printQueued=takeaway_print_enqueue(db(),$checkoutStore,$savedBill);
        }
        db()->commit();
    } catch (Throwable $exception) {
        if (db()->inTransaction()) db()->rollBack();
        $existingBillId = pos_find_bill_by_checkout_request($posStoreId, $checkoutRequestId);
        if ($existingBillId !== null) {
            respond_ok(['id' => $existingBillId, 'idempotent' => true, 'printQueued'=>$takeawayQueueStore && takeaway_print_has_receipt(db(),$posStoreId,$existingBillId)], 200);
        }
        if ($exception instanceof DomainException && in_array($exception->getCode(), [409, 422], true)) {
            respond_error($exception->getMessage(), $exception->getCode());
        }
        throw $exception;
    }
    realtime_publish($posStoreId, 'bill-created', ['id' => $id]);
    respond_ok(['id' => $id, 'printQueued'=>$printQueued], 201);
}

if ($method === 'PATCH' && $resource === 'bills') {
    $id = trim((string) ($body['id'] ?? ''));
    pos_assert_record_store('bills', $id, $user, $posStoreId);
    $userRole = (string) ($user['role'] ?? '');
    if ($userRole === 'server') {
        respond_error('Tài khoản phục vụ không được chỉnh sửa hóa đơn', 403);
    }
    if ($userRole === 'user') {
        $allowedCashierFields = ['id', 'storeId', 'paymentMethod'];
        foreach (array_keys($body) as $field) {
            if (!in_array($field, $allowedCashierFields, true)) {
                respond_error('Thu ngân chỉ được thay đổi phương thức thanh toán', 403);
            }
        }
        if (!isset($body['paymentMethod']) || !in_array($body['paymentMethod'], ['cash', 'transfer'], true)) {
            respond_error('Phương thức thanh toán không hợp lệ', 422);
        }
    }
    if (array_key_exists('shiftId', $body)) {
        if ($userRole !== 'admin') {
            respond_error('Chỉ quản trị viên được gán ca cho hóa đơn', 403);
        }
        respond_error('Để chuyển ca hóa đơn, dùng Quản lý ca để kiểm tra và lưu lý do điều chỉnh.', 422);
    }
    $fields = []; $params = ['id' => $id];
    $map = ['tableNumber'=>'table_number','note'=>'note','total'=>'total','subtotalBeforeSurcharge'=>'subtotal_before_surcharge','surchargeTotal'=>'surcharge_total','discountType'=>'discount_type','discountValue'=>'discount_value','discountAmount'=>'discount_amount','status'=>'status','paymentMethod'=>'payment_method','cashReceived'=>'cash_received','changeAmount'=>'change_amount','shiftId'=>'shift_id','cashierId'=>'cashier_id','cashierName'=>'cashier_name'];
    foreach ($map as $key => $column) if (array_key_exists($key, $body)) { $fields[] = "$column=:$key"; $params[$key] = $body[$key] === '' ? null : $body[$key]; }
    if (!empty($body['createdAt'])) { $fields[] = 'created_at=:createdAt'; $params['createdAt'] = pos_bill_mysql_datetime_utc($body['createdAt']); }
    if (($body['action'] ?? '') === 'cancel') { $fields[] = "status='cancelled'"; $fields[] = 'cancelled_at=NOW()'; $fields[] = 'cancelled_by=:cancelledBy'; $params['cancelledBy'] = trim((string) ($body['cancelledBy'] ?? '')); }
    db()->beginTransaction();
    try {
        if ($fields !== []) db()->prepare('UPDATE bills SET ' . implode(',', $fields) . ' WHERE id=:id')->execute($params);
        if (array_key_exists('items', $body) || array_key_exists('appliedSurcharges', $body)) {
            pos_replace_bill_children($id, $posStoreId, is_array($body['items'] ?? null) ? $body['items'] : [], is_array($body['appliedSurcharges'] ?? null) ? $body['appliedSurcharges'] : []);
        }
        if (array_key_exists('items', $body) || ($body['status'] ?? '') === 'completed') {
            ingredient_usage_capture_bill($posStoreId, $id, ingredient_usage_recipe_resolver());
        }
        db()->commit();
    } catch (Throwable $exception) { if (db()->inTransaction()) db()->rollBack(); throw $exception; }
    realtime_publish($posStoreId, 'bill-updated', ['id' => $id]);
    respond_ok(['updated' => true]);
}

if ($method === 'DELETE' && $resource === 'bills') {
    if (($user['role'] ?? '') !== 'admin') {
        respond_error('Chỉ quản trị viên được xóa hóa đơn', 403);
    }
    $id = trim((string) ($_GET['id'] ?? ''));
    pos_assert_record_store('bills', $id, $user, $posStoreId);
    db()->beginTransaction();
    try {
        db()->prepare('UPDATE kitchen_print_jobs SET bill_id=NULL WHERE bill_id=:id')->execute(['id' => $id]);
        db()->prepare('UPDATE bar_print_jobs SET bill_id=NULL WHERE bill_id=:id')->execute(['id' => $id]);
        ingredient_usage_delete_bill_snapshots($id);
        db()->prepare('DELETE FROM bills WHERE id=:id')->execute(['id' => $id]);
        db()->commit();
    } catch (Throwable $exception) { if (db()->inTransaction()) db()->rollBack(); throw $exception; }
    realtime_publish($posStoreId, 'bill-deleted', ['id' => $id]);
    respond_ok(['deleted' => true]);
}

if ($method === 'GET' && $resource === 'voucher-categories') {
    $categoryWhere = ['store_id=:category_store_id'];
    $historyWhere = ['store_id=:history_store_id', "TRIM(category)<>''"];
    $categoryParams = ['category_store_id' => $posStoreId];
    $historyParams = ['history_store_id' => $posStoreId];
    if (in_array($_GET['type'] ?? '', ['income', 'expense'], true)) {
        $categoryWhere[] = 'voucher_type=:category_type';
        $historyWhere[] = 'voucher_type=:history_type';
        $categoryParams['category_type'] = $_GET['type'];
        $historyParams['history_type'] = $_GET['type'];
    }

    // Read the two sources independently. Some older production tables use a
    // different collation; asking MySQL to UNION them raises error 1271.
    $categoryStatement = db()->prepare(
        'SELECT store_id,voucher_type,name FROM cash_voucher_categories WHERE ' . implode(' AND ', $categoryWhere)
    );
    $categoryStatement->execute($categoryParams);
    $historyStatement = db()->prepare(
        'SELECT store_id,voucher_type,category AS name FROM cash_vouchers WHERE ' . implode(' AND ', $historyWhere)
    );
    $historyStatement->execute($historyParams);

    $categoryRows = [];
    foreach (array_merge($categoryStatement->fetchAll(), $historyStatement->fetchAll()) as $row) {
        $name = trim((string) ($row['name'] ?? ''));
        if ($name === '') continue;
        $normalizedName = function_exists('mb_strtolower') ? mb_strtolower($name, 'UTF-8') : strtolower($name);
        $key = (string) $row['store_id'] . '|' . (string) $row['voucher_type'] . '|' . $normalizedName;
        $categoryRows[$key] = [...$row, 'name' => $name];
    }
    $categoryRows = array_values($categoryRows);
    usort($categoryRows, static fn(array $left, array $right): int => strnatcasecmp((string) $left['name'], (string) $right['name']));

    pos_polling_response(array_map(static fn(array $row): array => [
        'id' => hash('sha256', (string) $row['store_id'] . '|' . (string) $row['voucher_type'] . '|' . (string) $row['name']),
        'storeId' => (string) $row['store_id'],
        'type' => (string) $row['voucher_type'],
        'name' => (string) $row['name'],
    ], $categoryRows));
}

if ($method === 'GET' && $resource === 'voucher-evidences') {
    $limit = max(1, min(100, (int) ($_GET['limit'] ?? 50)));
    $statement = db()->prepare(
        "SELECT r.id,r.store_id,r.receipt_code,r.receipt_date,r.status,r.total_amount,r.created_at,
                supplier.supplier_name,receipt_store.name store_name,
                (SELECT COUNT(*) FROM inventory_receipt_images image_count WHERE image_count.receipt_id=r.id) image_count
         FROM inventory_receipts r
         INNER JOIN stores receipt_store ON receipt_store.id=r.store_id
         LEFT JOIN suppliers supplier
           ON supplier.id COLLATE utf8mb4_unicode_ci=r.supplier_id COLLATE utf8mb4_unicode_ci
         LEFT JOIN cash_vouchers voucher
           ON voucher.inventory_receipt_id COLLATE utf8mb4_unicode_ci=r.id COLLATE utf8mb4_unicode_ci
          AND voucher.cancelled_at IS NULL
         WHERE r.store_id IN (:store_id,:warehouse_store) AND r.status<>'cancelled' AND voucher.id IS NULL
           AND EXISTS (SELECT 1 FROM inventory_receipt_images image_exists WHERE image_exists.receipt_id=r.id)
         ORDER BY CASE WHEN r.status='pending_explanation' THEN 0 ELSE 1 END,r.created_at DESC LIMIT $limit"
    );
    $statement->execute(['store_id' => $posStoreId,'warehouse_store' => 'warehouse']);
    $rows = $statement->fetchAll();
    $images = pos_voucher_evidence_images(array_column($rows, 'id'));
    pos_polling_response(array_map(static fn(array $row): array => [
        'receiptId' => (string) $row['id'],
        'storeId' => (string) $row['store_id'],
        'storeName' => (string) $row['store_name'],
        'receiptCode' => (string) $row['receipt_code'],
        'receiptDate' => (string) $row['receipt_date'],
        'status' => (string) $row['status'],
        'totalAmount' => (float) $row['total_amount'],
        'supplierName' => $row['supplier_name'] ?: '',
        'createdAt' => (string) $row['created_at'],
        'imageCount' => (int) $row['image_count'],
        'images' => $images[(string) $row['id']] ?? [],
    ], $rows));
}

if ($method === 'GET' && $resource === 'transfer-sources') {
    $s=db()->prepare("SELECT * FROM cashier_shifts WHERE store_id=? AND cashier_uid=? AND status='open' ORDER BY opened_at DESC,id DESC LIMIT 1");
    $s->execute([$posStoreId,(string)$user['id']]);$receiver=$s->fetch();
    if (!$receiver) respond_error('Vui lòng mở ca hiện tại của bạn trước.',409);
    $cycle=takeaway_shift_info(db(),$receiver['id']);
    if ($cycle) {
        $s=db()->prepare('SELECT s.*,t.shift_number FROM cashier_shifts s JOIN takeaway_shift_sessions t ON t.shift_id=s.id WHERE s.store_id=? AND t.cycle_id=? AND s.opened_at<? ORDER BY s.opened_at,s.id');
        $s->execute([$posStoreId,$cycle['cycle_id'],$receiver['opened_at']]);
    } else {
        $s=db()->prepare('SELECT * FROM cashier_shifts WHERE store_id=? AND opened_at>=? AND opened_at<? ORDER BY opened_at,id');
        $s->execute([$posStoreId,substr($receiver['opened_at'],0,10).' 00:00:00',$receiver['opened_at']]);
    }
    respond_ok(['receiverId'=>$receiver['id'],'items'=>array_map(static fn(array $row):array=>['id'=>$row['id'],'label'=>cash_transfers_label($row)],$s->fetchAll())]);
}

if ($method === 'GET' && $resource === 'vouchers') {
    $where = ['voucher.store_id=:store_id']; $params = ['store_id' => trim((string) ($_GET['storeId'] ?? 'cafe'))];
    $voucherStatus = strtolower(trim((string) ($_GET['status'] ?? 'active')));
    if ($voucherStatus === 'cancelled') {
        if (!auth_has_permission($user, 'cash_vouchers.cancelled.view')) {
            api_error('Bạn không có quyền xem phiếu thu/chi đã hủy.', 403);
        }
        $where[] = 'voucher.cancelled_at IS NOT NULL';
    } else {
        $where[] = 'voucher.cancelled_at IS NULL';
    }
    if (pos_bool($_GET['unassignedOnly'] ?? false)) $where[] = "(voucher.shift_id IS NULL OR voucher.shift_id='')";
    if (!empty($_GET['shiftId'])) { $where[] = 'voucher.shift_id=:shift_id'; $params['shift_id'] = trim((string) $_GET['shiftId']); }
    if (!empty($_GET['shiftIds'])) {
        $shiftIds = array_values(array_filter(array_unique(array_map('trim', explode(',', (string) $_GET['shiftIds'])))));
        if ($shiftIds !== []) {
            $placeholders = [];
            foreach ($shiftIds as $index => $shiftId) { $key = 'shift_id_' . $index; $placeholders[] = ':' . $key; $params[$key] = $shiftId; }
            if (($_GET['includeSourceTransfers'] ?? '') === '1') {
                $sourcePlaceholders=[];
                foreach ($shiftIds as $index=>$shiftId) { $key='source_id_'.$index; $sourcePlaceholders[]=':'.$key; $params[$key]=$shiftId; }
                $where[]='(voucher.shift_id IN ('.implode(',',$placeholders).') OR voucher.source_shift_id IN ('.implode(',',$sourcePlaceholders).'))';
            } else $where[] = 'voucher.shift_id IN (' . implode(',', $placeholders) . ')';
        }
    }
    $businessDates=($_GET['dateBasis'] ?? '')==='business' && !empty(stores_find(db(),$posStoreId)['isTakeAway']);
    if ($businessDates) takeaway_shifts_schema(db());
    $dateColumn=$businessDates?takeaway_business_date_sql('voucher','happened_at',db()):'voucher.happened_at';
    if (!empty($_GET['startDate'])) { $where[] = "$dateColumn>=:start_date"; $date=pos_mysql_datetime($_GET['startDate']); $params['start_date'] = $businessDates?substr($date,0,10):$date; }
    if (!empty($_GET['endDate'])) { $where[] = "$dateColumn<=:end_date"; $date=pos_mysql_datetime($_GET['endDate']); $params['end_date'] = $businessDates?substr($date,0,10):$date; }
    $limit = pos_limit($_GET['limit'] ?? 500, 500);
    $statement = db()->prepare(
        'SELECT voucher.*,receipt.receipt_code,receipt.receipt_date,receipt.total_amount AS receipt_total_amount,
                supplier.supplier_name,source_shift.shift_type AS source_type,source_shift.opened_at AS source_opened,receiver_shift.shift_type AS receiver_type,receiver_shift.opened_at AS receiver_opened
         FROM cash_vouchers voucher
         LEFT JOIN cashier_shifts source_shift ON source_shift.id=voucher.source_shift_id AND source_shift.store_id=voucher.store_id
         LEFT JOIN cashier_shifts receiver_shift ON receiver_shift.id=voucher.shift_id AND receiver_shift.store_id=voucher.store_id
         LEFT JOIN inventory_receipts receipt
           ON receipt.id COLLATE utf8mb4_unicode_ci=voucher.inventory_receipt_id COLLATE utf8mb4_unicode_ci
         LEFT JOIN suppliers supplier
           ON supplier.id COLLATE utf8mb4_unicode_ci=receipt.supplier_id COLLATE utf8mb4_unicode_ci
         WHERE ' . implode(' AND ', $where) . " ORDER BY voucher.happened_at DESC,voucher.id DESC LIMIT $limit OFFSET " . pos_offset($_GET["offset"] ?? 0)
    );
    $statement->execute($params);
    $voucherRows = $statement->fetchAll();
    $evidenceImages = pos_voucher_evidence_images(array_column($voucherRows, 'inventory_receipt_id'));
    pos_polling_response(array_map(static fn(array $row): array => [
        'id'=>(string)$row['id'],'code'=>(string)$row['code'],'storeId'=>(string)$row['store_id'],'type'=>(string)$row['voucher_type'],
        'amount'=>(float)$row['amount'],'category'=>(string)$row['category'],'note'=>$row['note']?:'',
        'personName'=>$row['person_name']?:'','includeInCashFlow'=>(bool)$row['include_in_cash_flow'],'shiftId'=>$row['shift_id']?:'',
        'cashierId'=>$row['cashier_id']?:'','cashierName'=>$row['cashier_name']?:'','happenedAt'=>pos_timestamp($row['happened_at']),'createdAt'=>pos_bill_timestamp($row['created_at']),
        'cancelledAt'=>pos_bill_timestamp($row['cancelled_at']??null),'cancelledBy'=>$row['cancelled_by']?:'',
        'cancellationReason'=>$row['cancellation_reason']?:'','isCancelled'=>!empty($row['cancelled_at']),
        'inventoryReceiptId'=>$row['inventory_receipt_id']?:null,
        'sourceShiftId'=>$row['source_shift_id']?:null,'transferRequestId'=>$row['transfer_request_id']?:null,
        'sourceShiftLabel'=>$row['source_shift_id']?cash_transfers_label(['shift_type'=>$row['source_type'],'opened_at'=>$row['source_opened']]):null,
        'receiverShiftLabel'=>$row['source_shift_id']?cash_transfers_label(['shift_type'=>$row['receiver_type'],'opened_at'=>$row['receiver_opened']]):null,
        'evidence'=>$row['inventory_receipt_id'] ? [
            'receiptId'=>(string)$row['inventory_receipt_id'],'receiptCode'=>(string)($row['receipt_code']??''),
            'receiptDate'=>(string)($row['receipt_date']??''),'totalAmount'=>(float)($row['receipt_total_amount']??0),
            'supplierName'=>(string)($row['supplier_name']??''),
            'images'=>$evidenceImages[(string)$row['inventory_receipt_id']]??[],
        ] : null,
    ], $voucherRows));
}

if ($method === 'POST' && $resource === 'vouchers') {
    $id=uuidv4(); $type=($body['type']??'')==='expense'?'expense':'income'; $prefix=$type==='income'?'TTHD':'CTM';
    $code=$prefix.date('ymd').str_pad((string)random_int(0,999999),6,'0',STR_PAD_LEFT);
    $receiptId = $type === 'expense' ? (trim((string)($body['inventoryReceiptId']??'')) ?: null) : null;
    db()->beginTransaction();
    try {
    $transfer=cash_transfers_prepare(db(),$body,$user,$posStoreId);
    if (isset($transfer['existingId'])) { db()->commit(); respond_ok(['id'=>$transfer['existingId']],200); }
    pos_validate_shift_for_write($body, $user, $posStoreId);
    if (!empty($transfer['sourceShiftId'])) {
        $body['shiftId']=$transfer['shiftId'];$body['cashierId']=(string)$user['id'];$body['cashierName']=(string)($user['name']??$user['display_name']??'');
    }
    if ($receiptId !== null) {
        $receipt = db()->prepare(
            'SELECT id FROM inventory_receipts
             WHERE id=:id AND store_id IN (:store_id,:warehouse_store) AND status<>:cancelled_status
               AND EXISTS (SELECT 1 FROM inventory_receipt_images image WHERE image.receipt_id=inventory_receipts.id)
             LIMIT 1 FOR UPDATE'
        );
        $receipt->execute(['id'=>$receiptId,'store_id'=>$posStoreId,'warehouse_store'=>'warehouse','cancelled_status'=>'cancelled']);
        if (!$receipt->fetchColumn()) respond_error('Minh chứng nhập hàng không hợp lệ hoặc không thuộc cửa hàng này.', 422);
        $used = db()->prepare('SELECT id FROM cash_vouchers WHERE inventory_receipt_id=:receipt_id AND cancelled_at IS NULL LIMIT 1');
        $used->execute(['receipt_id'=>$receiptId]);
        if ($used->fetchColumn()) respond_error('Bộ ảnh nhập hàng này đã được gắn với một phiếu chi đang hiệu lực.', 409);
    }
    pos_remember_voucher_category($posStoreId, $type, trim((string)($body['category']??'')));
    db()->prepare('INSERT INTO cash_vouchers (id,code,store_id,voucher_type,amount,category,note,person_name,include_in_cash_flow,happened_at,shift_id,cashier_id,cashier_name,inventory_receipt_id,source_shift_id,transfer_request_id) VALUES (:id,:code,:store_id,:type,:amount,:category,:note,:person_name,:included,:happened_at,:shift_id,:cashier_id,:cashier_name,:receipt_id,:source_shift_id,:transfer_request_id)')->execute([
        'id'=>$id,'code'=>$code,'store_id'=>trim((string)($body['storeId']??'cafe')),'type'=>$type,'amount'=>(float)($body['amount']??0),
        'category'=>trim((string)($body['category']??'')),'note'=>trim((string)($body['note']??'')),
        'person_name'=>trim((string)($body['personName']??'')),'included'=>pos_bool($body['includeInCashFlow']??true,true)?1:0,
        'happened_at'=>pos_mysql_datetime($body['happenedAt']??'now'),'shift_id'=>trim((string)($body['shiftId']??''))?:null,
        'cashier_id'=>trim((string)($body['cashierId']??''))?:null,'cashier_name'=>trim((string)($body['cashierName']??''))?:null,
        'receipt_id'=>$receiptId,'source_shift_id'=>$transfer['sourceShiftId'],'transfer_request_id'=>$transfer['transferRequestId'],
    ]);
    db()->commit();
    } catch (CashTransferError $error) {
        if (db()->inTransaction()) db()->rollBack();
        respond_error($error->getMessage(),$error->status);
    } catch (Throwable $exception) {
        if (db()->inTransaction()) db()->rollBack();
        throw $exception;
    }
    respond_ok(['id'=>$id],201);
}

if ($method === 'PATCH' && $resource === 'vouchers') {
    $id = trim((string)($body['id']??''));
    pos_assert_record_store('cash_vouchers', $id, $user, $posStoreId);
    $voucherStatement = db()->prepare('SELECT voucher_type,cancelled_at,source_shift_id FROM cash_vouchers WHERE id=:id AND store_id=:store_id LIMIT 1');
    $voucherStatement->execute(['id'=>$id,'store_id'=>$posStoreId]);
    $voucher = $voucherStatement->fetch();
    if (!$voucher) respond_error('Không tìm thấy phiếu thu/chi', 404);

    if (($body['action'] ?? '') === 'cancel') {
        if (!auth_has_permission($user, 'cash_vouchers.cancel')) {
            respond_error('Tài khoản chưa được phân quyền hủy phiếu thu/chi', 403);
        }
        if (!empty($voucher['cancelled_at'])) respond_error('Phiếu thu/chi đã được hủy trước đó', 409);
        $reason = trim((string)($body['reason'] ?? ''));
        if ($reason === '') respond_error('Vui lòng nhập lý do hủy phiếu', 422);
        $cancelStatement = db()->prepare('UPDATE cash_vouchers SET cancelled_at=NOW(),cancelled_by=:cancelled_by,cancellation_reason=:reason WHERE id=:id AND cancelled_at IS NULL');
        $cancelStatement->execute([
            'id'=>$id,
            'cancelled_by'=>(string)($user['id'] ?? ''),
            'reason'=>mb_substr($reason, 0, 500),
        ]);
        if ($cancelStatement->rowCount() !== 1) respond_error('Phiếu thu/chi vừa được hủy bởi tài khoản khác', 409);
        realtime_publish($posStoreId, 'vouchers-updated', ['id'=>$id,'action'=>'cancelled']);
        respond_ok(['cancelled'=>true]);
    }

    if (!empty($voucher['cancelled_at'])) respond_error('Không thể sửa phiếu thu/chi đã hủy', 409);
    $fields = [];
    $params = ['id'=>$id];
    if (array_key_exists('category', $body)) {
        $category = trim((string)$body['category']);
        if ($category === '') respond_error('Tên phiếu không được để trống', 422);
        $fields[] = 'category=:category';
        $params['category'] = $category;
    }
    if (array_key_exists('amount', $body)) {
        if (!empty($voucher['source_shift_id'])) respond_error('Hủy phiếu và lập lại để đổi số tiền chuyển ca.',422);
        if (($user['role'] ?? '') === 'user') {
            respond_error('Thu ngân không được phép sửa giá trị phiếu thu/chi', 403);
        }
        $amount = (float)$body['amount'];
        if ($amount <= 0) respond_error('Giá trị phiếu phải lớn hơn 0', 422);
        $fields[] = 'amount=:amount';
        $params['amount'] = $amount;
    }
    if (array_key_exists('inventoryReceiptId', $body)) {
        $receiptId = trim((string)($body['inventoryReceiptId'] ?? '')) ?: null;
        if ((string)$voucher['voucher_type'] !== 'expense' && $receiptId !== null) {
            respond_error('Chỉ phiếu chi mới được gắn minh chứng nhập hàng', 422);
        }
        if ($receiptId !== null) {
            $receipt = db()->prepare(
                'SELECT id FROM inventory_receipts
                 WHERE id=:id AND store_id IN (:store_id,:warehouse_store) AND status<>:cancelled_status
                   AND EXISTS (SELECT 1 FROM inventory_receipt_images image WHERE image.receipt_id=inventory_receipts.id)
                 LIMIT 1'
            );
            $receipt->execute(['id'=>$receiptId,'store_id'=>$posStoreId,'warehouse_store'=>'warehouse','cancelled_status'=>'cancelled']);
            if (!$receipt->fetchColumn()) respond_error('Minh chứng nhập hàng không hợp lệ hoặc không thuộc cửa hàng này.', 422);
            $used = db()->prepare('SELECT id FROM cash_vouchers WHERE inventory_receipt_id=:receipt_id AND id<>:voucher_id AND cancelled_at IS NULL LIMIT 1');
            $used->execute(['receipt_id'=>$receiptId,'voucher_id'=>$id]);
            if ($used->fetchColumn()) respond_error('Bộ ảnh nhập hàng này đã được gắn với một phiếu chi đang hiệu lực.', 409);
        }
        $fields[] = 'inventory_receipt_id=:inventory_receipt_id';
        $params['inventory_receipt_id'] = $receiptId;
    }
    if ($fields === []) respond_error('Không có nội dung cần cập nhật', 422);
    db()->prepare('UPDATE cash_vouchers SET ' . implode(',', $fields) . ' WHERE id=:id')->execute($params);
    if (isset($params['category'])) pos_remember_voucher_category($posStoreId, (string)$voucher['voucher_type'], (string)$params['category']);
    realtime_publish($posStoreId, 'vouchers-updated', ['id'=>$id,'action'=>'updated']);
    respond_ok(['updated'=>true]);
}

if ($method === 'GET' && $resource === 'shifts') {
    if (($_GET['openingMinimum'] ?? '') === '1') {
        $config = stores_find(db(), $posStoreId);
        $minimum = null;
        $reserve = opening_cash_reserve($posStoreId, $config['name'] ?? '');
        if (!empty($config['takeawayShiftEnabled']) && $reserve !== null) {
            $query = db()->prepare('SELECT c.id, a.shift_number FROM takeaway_business_cycles c
                JOIN user_takeaway_shifts a ON a.store_id=c.store_id
                WHERE c.store_id=? AND c.closed_at IS NULL AND c.business_date=? AND a.user_id=? AND a.shift_number>1');
            $query->execute([$posStoreId, date('Y-m-d'), $user['id']]);
            if ($slot = $query->fetch(PDO::FETCH_ASSOC)) {
                $minimum = takeaway_opening_minimum(db(), $posStoreId, $slot['id'], (int)$slot['shift_number'], $reserve);
            }
        }
        respond_ok(['minimum'=>$minimum]);
    }
    if (($_GET['closedHistory'] ?? '') === '1') {
        try { respond_ok(shift_closing_history(db(), $posStoreId, $user, max(0, (int)($_GET['offset'] ?? 0)))); }
        catch (ShiftManagementError $e) { respond_error($e->getMessage(), $e->status); }
    }
    if (($_GET['closingReport'] ?? '') === '1') {
        try { respond_ok(['report'=>takeaway_shift_report(db(),$posStoreId,trim((string)($_GET['id']??'')),$user)]); }
        catch (ShiftManagementError $e) { respond_error($e->getMessage(),$e->status); }
    }
    if (($_GET['checkReopen'] ?? '') === '1') {
        $cashierUid = ($user['role'] ?? '') === 'user' ? (string)$user['id'] : trim((string)($_GET['cashierUid'] ?? ''));
        $config=stores_find(db(),$posStoreId);
        if (!empty($config['takeawayShiftEnabled'])) {
            $statement=db()->prepare("SELECT s.* FROM cashier_shifts s JOIN takeaway_shift_sessions t ON t.shift_id=s.id JOIN takeaway_business_cycles c ON c.id=t.cycle_id JOIN user_takeaway_shifts a ON a.store_id=s.store_id AND a.shift_number=t.shift_number WHERE s.store_id=? AND a.user_id=? AND c.closed_at IS NULL AND s.status='closed' ORDER BY s.opened_at DESC LIMIT 1");
            $statement->execute([$posStoreId,$cashierUid]);$row=$statement->fetch();
            respond_ok(['item'=>$row?pos_shift_payload($row):null]);
        }
        $statement = db()->prepare("SELECT * FROM cashier_shifts WHERE store_id=? AND cashier_uid=? AND shift_type=? AND status='closed' AND opened_at>=? AND opened_at<? ORDER BY opened_at DESC LIMIT 1");
        $statement->execute([$posStoreId,$cashierUid,(string)($_GET['shiftType'] ?? ''),date('Y-m-d 00:00:00'),date('Y-m-d 00:00:00',strtotime('+1 day'))]);
        $row=$statement->fetch();
        respond_ok(['item'=>$row ? pos_shift_payload($row) : null]);
    }

    if (!empty($_GET['startDate']) && !empty($_GET['endDate']) && in_array($_GET['shiftType'] ?? '', ['shift_1','shift_2','shift_3','single','all'], true)) {
        $statement = db()->prepare(
            "SELECT s.*,t.cycle_id,t.shift_number,t.shift_count,t.is_final,c.business_date
             FROM cashier_shifts s
             LEFT JOIN takeaway_shift_sessions t ON t.shift_id=s.id AND t.store_id=s.store_id
             LEFT JOIN takeaway_business_cycles c ON c.id=t.cycle_id AND c.store_id=s.store_id
             WHERE s.store_id=:store_id
               AND (:all_shifts = 1 OR CASE WHEN t.shift_number=1 THEN 'shift_1'
                        WHEN t.shift_number=2 THEN 'shift_2'
                        WHEN t.shift_number=3 THEN 'shift_3'
                        ELSE s.shift_type END=:shift_type)
               AND COALESCE(c.business_date,s.opened_at)>=:start_date
               AND COALESCE(c.business_date,s.opened_at)<=:end_date
             ORDER BY s.opened_at ASC"
        );
        $statement->execute([
            'store_id' => $posStoreId,
            'all_shifts' => (int) ($_GET['shiftType'] === 'all'),
            'shift_type' => $_GET['shiftType'],
            'start_date' => substr(pos_mysql_datetime($_GET['startDate']), 0, 10),
            'end_date' => pos_mysql_datetime($_GET['endDate']),
        ]);
        pos_polling_response(array_map('pos_shift_payload', $statement->fetchAll()));
    }
    $statement=db()->prepare("SELECT * FROM cashier_shifts WHERE store_id=:store_id AND cashier_uid=:cashier_uid AND status='open' ORDER BY opened_at DESC LIMIT 1");
    $statement->execute(['store_id'=>trim((string)($_GET['storeId']??'')),'cashier_uid'=>trim((string)($_GET['cashierUid']??''))]); $row=$statement->fetch();
    if(!$row) respond_ok(['item'=>null]);
    respond_ok(['item'=>pos_shift_payload($row)]);
}

if ($method === 'POST' && $resource === 'shifts') {
    $storeId = $posStoreId;
    $cashierUid = ($user['role'] ?? '') === 'user'
        ? (string) $user['id']
        : trim((string) ($body['cashierUid'] ?? ''));
    $cashierName = trim((string) ($body['cashierName'] ?? ($user['displayName'] ?? 'Thu ngân')));
    $deviceId = substr(trim((string) ($body['deviceId'] ?? '')), 0, 100);
    $deviceName = substr(trim((string) ($body['deviceName'] ?? '')), 0, 255);
    if ($cashierUid === '' || $deviceId === '') {
        respond_error('Thiếu thông tin tài khoản hoặc thiết bị mở ca', 422);
    }
    $storeConfig=stores_find(db(),$storeId);
    if (!opening_cash_valid($body['openingCash'] ?? null, !empty($storeConfig['isTakeAway']))) {
        respond_error(!empty($storeConfig['isTakeAway']) ? 'Tiền mặt đầu ca phải từ 0 trở lên' : 'Tiền mặt đầu ca phải lớn hơn 0', 422);
    }
    $openingCash = (float) $body['openingCash'];

    if (!empty($storeConfig['isTakeAway']) && !empty($storeConfig['takeawayShiftEnabled'])) {
        if ($cashierUid !== (string)$user['id']) respond_error('Chỉ được mở ca được phân cho tài khoản hiện tại.',403);
        try {
            $result=takeaway_shift_open(db(),$storeId,$cashierUid,$cashierName,$body);
            realtime_publish($storeId,'shifts-updated',['id'=>$result['item']['id'],'action'=>'opened']);
            respond_ok(['item'=>pos_shift_payload($result['item']),'alreadyOpen'=>$result['alreadyOpen']],$result['alreadyOpen']?200:201);
        } catch (ShiftManagementError $e) { respond_error($e->getMessage(),$e->status); }
    }

    $lockName = 'pos_shift_' . substr(hash('sha256', $storeId . '|' . $cashierUid), 0, 48);
    $lockStatement = db()->prepare('SELECT GET_LOCK(:lock_name, 5)');
    $lockStatement->execute(['lock_name' => $lockName]);
    if ((int) $lockStatement->fetchColumn() !== 1) {
        respond_error('Không thể khóa thao tác mở ca, vui lòng thử lại', 503);
    }

    $alreadyOpen = false;
    $shiftRow = null;
    try {
        db()->beginTransaction();
        $storeLock=db()->prepare('SELECT * FROM stores WHERE id=?'.(db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':''));
        $storeLock->execute([$storeId]);
        $lockedConfig=$storeLock->fetch();
        if (!$lockedConfig || !$lockedConfig['is_active'] || $lockedConfig['deleted_at']!==null) {
            db()->rollBack();
            respond_error('Quầy không còn hoạt động.',409);
        }
        if (!empty($lockedConfig['takeaway_shift_enabled'])) {
            db()->rollBack();
            respond_error('Cấu hình ca đã thay đổi. Vui lòng tải lại POS để mở ca được phân.',409);
        }
        $find = db()->prepare(
            "SELECT * FROM cashier_shifts
             WHERE store_id=:store_id AND cashier_uid=:cashier_uid AND status='open'
             ORDER BY opened_at DESC LIMIT 1"
        );
        $find->execute(['store_id' => $storeId, 'cashier_uid' => $cashierUid]);
        $shiftRow = $find->fetch();

        if ($shiftRow) {
            $alreadyOpen = true;
        } else {
            $requestedShift=(string)($body['shiftType'] ?? 'single');
            if (in_array($requestedShift,['shift_1','shift_2','shift_3'],true)) {
                $requestedNumber=(int)substr($requestedShift,-1);
                for ($number=1;$number<$requestedNumber;$number++) {
                    $prior=db()->prepare('SELECT status FROM cashier_shifts WHERE store_id=? AND shift_type=? AND opened_at>=? AND opened_at<?');
                    $prior->execute([$storeId,'shift_'.$number,date('Y-m-d 00:00:00'),date('Y-m-d 00:00:00',strtotime('+1 day'))]);
                    $statuses=$prior->fetchAll(PDO::FETCH_COLUMN);
                    if (!$statuses || in_array('open',$statuses,true)) {
                        db()->rollBack();
                        respond_error('Phải mở và đóng Ca '.$number.' trong hôm nay trước khi mở Ca '.$requestedNumber.'.',409);
                    }
                }
            }
            $previous = db()->prepare("SELECT id FROM cashier_shifts WHERE store_id=? AND cashier_uid=? AND shift_type=? AND status='closed' AND opened_at>=? AND opened_at<? LIMIT 1");
            $previous->execute([$storeId,$cashierUid,(string)($body['shiftType'] ?? 'single'),date('Y-m-d 00:00:00'),date('Y-m-d 00:00:00',strtotime('+1 day'))]);
            if ($previous->fetchColumn() && ($body['confirmReopen'] ?? false) !== true) {
                respond_error('Ca này đã được mở và đóng trong hôm nay. Hãy kiểm tra và xác nhận mở thêm ca.', 409);
            }
            $id = uuidv4();
            db()->prepare(
                'INSERT INTO cashier_shifts (
                    id,store_id,cashier_uid,cashier_name,shift_type,status,
                    opening_cash,open_note,opened_by_device_id,opened_by_device_name,opened_at
                 ) VALUES (
                    :id,:store_id,:cashier_uid,:cashier_name,:shift_type,\'open\',
                    :opening_cash,:open_note,:device_id,:device_name,:opened_at
                 )'
            )->execute([
                'id' => $id,
                'store_id' => $storeId,
                'cashier_uid' => $cashierUid,
                'cashier_name' => $cashierName,
                'shift_type' => in_array($body['shiftType'] ?? 'single', ['shift_1','shift_2','shift_3','single'], true) ? $body['shiftType'] : 'single',
                'opening_cash' => $openingCash,
                // Use the same local clock as closed_at and takeaway shifts, not MySQL's UTC default.
                'opened_at' => date('Y-m-d H:i:s'),
                'open_note' => trim((string) ($body['openNote'] ?? '')),
                'device_id' => $deviceId,
                'device_name' => $deviceName !== '' ? $deviceName : 'Thiết bị POS',
            ]);
            $find->execute(['store_id' => $storeId, 'cashier_uid' => $cashierUid]);
            $shiftRow = $find->fetch();
        }
        db()->commit();
    } finally {
        if (db()->inTransaction()) db()->rollBack();
        $release = db()->prepare('SELECT RELEASE_LOCK(:lock_name)');
        $release->execute(['lock_name' => $lockName]);
    }

    if (!$shiftRow) {
        respond_error('Không thể tải ca vừa mở', 500);
    }
    realtime_publish($posStoreId, 'shifts-updated', ['id' => (string) $shiftRow['id'], 'action' => $alreadyOpen ? 'synced' : 'opened']);
    respond_ok(
        ['item' => pos_shift_payload($shiftRow), 'alreadyOpen' => $alreadyOpen],
        $alreadyOpen ? 200 : 201
    );
}

if ($method === 'PATCH' && $resource === 'shifts') {
    $id = trim((string)($body['id'] ?? ''));
    pos_assert_record_store('cashier_shifts', $id, $user, $posStoreId);
    if (takeaway_shift_info(db(),$id)) {
        try {
            if (isset($body['expectedOpenedAt'])) $body['expectedOpenedAt']=pos_mysql_datetime($body['expectedOpenedAt']);
            $result=takeaway_shift_close(db(),$posStoreId,$id,$user,$body);
            revsheet_queue_closed_shift(db(),$posStoreId,$id);
            realtime_publish($posStoreId,'shifts-updated',['id'=>$id,'action'=>'closed']);
            respond_ok(['updated'=>true]+$result);
        } catch (ShiftManagementError $e) { respond_error($e->getMessage(),$e->status); }
    }
    if (!isset($body['closingCash']) || !is_numeric($body['closingCash']) || (float)$body['closingCash'] < 0) {
        respond_error('Tiền mặt cuối ca không hợp lệ.', 422);
    }
    shift_report_products_schema(db());
    $withTill = shift_tracks_till($posStoreId, stores_find(db(), $posStoreId)['name'] ?? '');
    db()->beginTransaction();
    try {
        $shift = shift_management_find(db(), $posStoreId, $id, true);
        shift_validate_active_use($shift, $user, true);
        shift_management_recalculate(db(), $shift);
        $current = shift_management_find(db(), $posStoreId, $id, true);
        shift_validate_close_preview($current, is_array($body['summary'] ?? null) ? $body['summary'] : [],
            isset($body['expectedOpenedAt']) ? pos_mysql_datetime($body['expectedOpenedAt']) : null);
        db()->prepare("UPDATE cashier_shifts SET status='closed',closed_at=:closed_at,closing_cash=:closing_cash,close_note=:close_note WHERE id=:id")->execute([
            'id'=>$id,'closed_at'=>date('Y-m-d H:i:s'),'closing_cash'=>(float)$body['closingCash'],'close_note'=>trim((string)($body['closeNote'] ?? '')),
        ]);
        $closedShift = shift_management_find(db(),$posStoreId,$id);
        $dailyProducts = shift_report_products(db(),$posStoreId,substr($closedShift['opened_at'],0,10),$closedShift['closed_at']);
        shift_report_products_save(db(),$posStoreId,$id,$dailyProducts);
        $transferOut = $withTill ? cash_transfers_outgoing(db(), $posStoreId, $id) : null;
        db()->commit();
    } catch (ShiftManagementError $error) {
        if (db()->inTransaction()) db()->rollBack();
        respond_error($error->getMessage(), $error->status);
    } catch (Throwable $error) {
        if (db()->inTransaction()) db()->rollBack();
        throw $error;
    }
    revsheet_queue_closed_shift(db(),$posStoreId,$id);
    realtime_publish($posStoreId,'shifts-updated',['id'=>$id,'action'=>'closed']);
    respond_ok(['updated'=>true,'closedAt'=>$closedShift['closed_at'],'dailyProducts'=>$dailyProducts] + ($transferOut === null ? [] : ['transferOut'=>$transferOut]));
}

if ($method === 'GET' && $resource === 'live-orders') {
    $statement=db()->prepare("SELECT * FROM live_orders WHERE store_id=:store_id AND status='open' ORDER BY updated_at DESC"); $statement->execute(['store_id'=>trim((string)($_GET['storeId']??''))]); $rows=$statement->fetchAll();
    $ids=array_map(static fn(array $row):string=>(string)$row['id'],$rows); $items=[];
    if($ids!==[]){$p=implode(',',array_fill(0,count($ids),'?'));$s=db()->prepare("SELECT * FROM live_order_items WHERE live_order_id IN ($p) ORDER BY id");$s->execute($ids);foreach($s->fetchAll() as $item)$items[(string)$item['live_order_id']][]=['menuId'=>(string)$item['menu_id'],'name'=>(string)$item['name'],'price'=>(float)$item['price'],'quantity'=>(float)$item['quantity'],'note'=>$item['note']?:'','category'=>$item['category']?:''];}
    pos_polling_response(array_map(static function (array $row) use ($items): array {
        $order = ['id'=>(string)$row['id'],'storeId'=>(string)$row['store_id'],'orderKey'=>(string)$row['order_key'],'tableNumber'=>(string)$row['order_key'],'status'=>(string)$row['status'],'items'=>$items[(string)$row['id']]??[],'createdAt'=>pos_bill_timestamp($row['created_at']),'updatedAt'=>pos_bill_timestamp($row['updated_at'])];
        if (isset($row['disco_gifts'])) $order['discoGifts'] = json_decode($row['disco_gifts'], true) ?: [];
        return $order;
    }, $rows));
}

if ($method === 'PUT' && $resource === 'live-orders') {
    $storeId=trim((string)($body['storeId']??''));$orderKey=trim((string)($body['orderKey']??''));$id=$storeId.'__'.hash('sha256',strtolower($orderKey));$items=is_array($body['items']??null)?$body['items']:[];
    $gifts = null;
    if (array_key_exists('discoGifts', $body)) {
        try {
            $gifts = disco_gifts_draft(stores_find(db(), $storeId) ?? [], $body['discoGifts']);
        } catch (DomainException $error) {
            respond_error($error->getMessage(), 422);
        }
        auth_ensure_column('live_orders', 'disco_gifts', 'TEXT NULL');
    }

    db()->beginTransaction();
    try {
        db()->prepare("INSERT INTO live_orders (id,store_id,order_key,status) VALUES (:id,:store_id,:order_key,'open') ON DUPLICATE KEY UPDATE order_key=VALUES(order_key),status='open',updated_at=NOW()")
            ->execute(['id'=>$id,'store_id'=>$storeId,'order_key'=>$orderKey]);
        if ($gifts !== null) {
            db()->prepare('UPDATE live_orders SET disco_gifts=? WHERE id=?')
                ->execute([$gifts ? json_encode($gifts, JSON_THROW_ON_ERROR) : null, $id]);
        }
        db()->prepare('DELETE FROM live_order_items WHERE live_order_id=:id')->execute(['id'=>$id]);
        $insert = db()->prepare('INSERT INTO live_order_items (live_order_id,menu_id,name,price,quantity,note,category) VALUES (:id,:menu_id,:name,:price,:quantity,:note,:category)');
        foreach ($items as $item) {
            $insert->execute(['id'=>$id,'menu_id'=>trim((string)($item['menuId']??'')),'name'=>trim((string)($item['name']??'')),'price'=>(float)($item['price']??0),'quantity'=>(float)($item['quantity']??0),'note'=>(string)($item['note']??''),'category'=>trim((string)($item['category']??''))]);
        }
        db()->commit();
    } catch (Throwable $error) {
        if (db()->inTransaction()) db()->rollBack();
        throw $error;
    }
    realtime_publish($storeId,'live-orders-updated',['id'=>$id,'orderKey'=>$orderKey,'action'=>'updated']);
    respond_ok(['id'=>$id]);
}

if ($method === 'DELETE' && $resource === 'live-orders') {
    $storeId=trim((string)($_GET['storeId']??''));$orderKey=trim((string)($_GET['orderKey']??''));db()->prepare('DELETE FROM live_orders WHERE store_id=:store_id AND order_key=:order_key')->execute(['store_id'=>$storeId,'order_key'=>$orderKey]);realtime_publish($storeId,'live-orders-updated',['orderKey'=>$orderKey,'action'=>'deleted']);respond_ok(['deleted'=>true]);
}

if (in_array($resource, ['kitchen-jobs','bar-jobs'], true)) {
    $prefix=$resource==='kitchen-jobs'?'kitchen':'bar';$jobTable=$prefix.'_print_jobs';$itemTable=$prefix.'_print_job_items';
    if($prefix==='bar') pos_ensure_bar_workflow_columns();
    if($method==='GET'){
        $view=$prefix==='bar'?trim((string)($_GET['view']??'')):'';
        $where=$view==='board'?"workflow_status<>'collected'":($view==='history'?"workflow_status='collected'":"status='pending'");
        $params=['store_id'=>trim((string)($_GET['storeId']??''))];
        // Filter before loading items; keep the print-agent queue independent of the day.
        if ($prefix==='bar' && in_array($view,['board','history'],true)) {
            $timezone=new DateTimeZone('Asia/Ho_Chi_Minh');
            $date=trim((string)($_GET['date']??(new DateTimeImmutable('now',$timezone))->format('Y-m-d')));
            $day=DateTimeImmutable::createFromFormat('!Y-m-d',$date,$timezone);
            if (!$day || $day->format('Y-m-d')!==$date) respond_error('Ngày pha chế không hợp lệ',422);
            $where.=' AND created_at>=:day_start AND created_at<:day_end';
            // bar_print_jobs timestamps are stored as UTC DATETIME values.
            // Convert the local business-day boundaries before querying them.
            $utc=new DateTimeZone('UTC');
            $params['day_start']=$day->setTimezone($utc)->format('Y-m-d H:i:s');
            $params['day_end']=$day->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s');
        }
        $order=$view==='history'?'COALESCE(collected_at, workflow_updated_at, created_at) DESC':'created_at';
        $limit=$view==='history'?' LIMIT 100':'';
        $select=$prefix==='bar'?"{$jobTable}.*,COALESCE((SELECT cashier_name FROM bills WHERE bills.id={$jobTable}.bill_id LIMIT 1),'') AS created_by_name":"{$jobTable}.*";
        $statement=db()->prepare("SELECT {$select} FROM {$jobTable} WHERE store_id=:store_id AND {$where} ORDER BY {$order},id{$limit}");$statement->execute($params);$rows=$statement->fetchAll();$ids=array_map(static fn(array $r):string=>(string)$r['id'],$rows);$items=pos_job_items($itemTable,$ids);pos_polling_response(array_map(static fn(array $row):array=>['id'=>(string)$row['id'],'storeId'=>(string)$row['store_id'],'orderKey'=>(string)$row['table_number'],'tableNumber'=>(string)$row['table_number'],'sourceBillId'=>$row['bill_id']?:'','createdByName'=>(string)($row['created_by_name']??''),'items'=>$items[(string)$row['id']]??[],'status'=>(string)$row['status'],'workflowStatus'=>(string)($row['workflow_status']??'new'),'createdAt'=>pos_bill_timestamp($row['created_at']),'workflowUpdatedAt'=>pos_bill_timestamp($row['workflow_updated_at']??null),'collectedAt'=>pos_bill_timestamp($row['collected_at']??null),'printedAt'=>pos_bill_timestamp($row['printed_at']),'printedByTerminal'=>$row['terminal_name']?:''],$rows));
    }
    if($method==='POST'){
        $sourceBillId=trim((string)($body['sourceBillId']??''));
        if($prefix==='bar'&&$sourceBillId!==''){
            $existing=db()->prepare('SELECT id FROM bar_print_jobs WHERE store_id=:store_id AND bill_id=:bill_id LIMIT 1');
            $existing->execute(['store_id'=>$posStoreId,'bill_id'=>$sourceBillId]);
            $existingId=$existing->fetchColumn();
            if($existingId!==false) respond_ok(['id'=>(string)$existingId,'idempotent'=>true],200);
        }
        $id=uuidv4();
        $items=is_array($body['items']??null)?pos_filter_preparation_print_items($posStoreId,$body['items']):[];
        if($items===[]) respond_ok(['id'=>'','skipped'=>true],200);
        db()->beginTransaction();
        try{
            db()->prepare("INSERT INTO {$jobTable} (id,store_id,bill_id,table_number,status,note,created_at) VALUES (:id,:store_id,:bill_id,:table_number,'pending',:note,:created_at)")->execute([
                'id'=>$id,
                'store_id'=>trim((string)($body['storeId']??'')),
                'bill_id'=>$sourceBillId?:null,
                'table_number'=>trim((string)($body['tableNumber']??'')),
                'note'=>trim((string)($body['orderKey']??'')),
                'created_at'=>gmdate('Y-m-d H:i:s'),
            ]);
            $s=db()->prepare("INSERT INTO {$itemTable} (job_id,menu_id,name,quantity,note) VALUES (:job_id,:menu_id,:name,:quantity,:note)");
            foreach($items as $item)$s->execute(['job_id'=>$id,'menu_id'=>trim((string)($item['menuId']??'')),'name'=>trim((string)($item['name']??'')),'quantity'=>(float)($item['quantity']??0),'note'=>trim((string)($item['note']??''))]);
            db()->commit();
        }catch(Throwable $e){
            if(db()->inTransaction()) db()->rollBack();
            throw $e;
        }
        realtime_publish($posStoreId,$prefix.'-jobs-updated',['id'=>$id,'action'=>'created']);
        respond_ok(['id'=>$id],201);
    }
    if($method==='PATCH'){
        $id=trim((string)($body['id']??''));pos_assert_record_store($jobTable,$id,$user,$posStoreId);
        if($prefix==='bar'&&array_key_exists('workflowStatus',$body)){
            $workflowStatus=trim((string)$body['workflowStatus']);
            if(!in_array($workflowStatus,['new','preparing','ready','collected'],true)) respond_error('Trạng thái pha chế không hợp lệ',422);
            $updatedAt=gmdate('Y-m-d H:i:s');
            db()->prepare("UPDATE bar_print_jobs SET workflow_status=:workflow_status,workflow_updated_at=:updated_at,collected_at=:collected_at WHERE id=:id")->execute(['id'=>$id,'workflow_status'=>$workflowStatus,'updated_at'=>$updatedAt,'collected_at'=>$workflowStatus==='collected'?$updatedAt:null]);
        }else{
            db()->prepare("UPDATE {$jobTable} SET status='printed',printed_at=:printed_at,terminal_name=:terminal WHERE id=:id")->execute(['id'=>$id,'printed_at'=>gmdate('Y-m-d H:i:s'),'terminal'=>trim((string)($body['terminalName']??''))]);
        }
        realtime_publish($posStoreId,$prefix.'-jobs-updated',['id'=>$id,'action'=>'updated']);
        respond_ok(['updated'=>true]);
    }
}

respond_error('POS resource not found', 404);
