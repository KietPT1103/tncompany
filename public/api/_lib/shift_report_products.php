<?php
declare(strict_types=1);

function shift_report_products_schema(PDO $pdo): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS shift_product_report_snapshots (shift_id VARCHAR(64) PRIMARY KEY, store_id VARCHAR(32) NOT NULL, report_json TEXT NOT NULL)');
}

/** Vietnam-local calendar date; count all completed sales through closing time. */
function shift_report_products(PDO $pdo, string $storeId, string $date, string $closedAt): array
{
    $storeQuery = $pdo->prepare('SELECT * FROM stores WHERE id=?');
    $storeQuery->execute([$storeId]);
    $store = $storeQuery->fetch(PDO::FETCH_ASSOC);
    $products = json_decode($store['shift_report_products_json'] ?? '[]', true) ?: [];
    $result = ['date'=>$date,'items'=>[]];
    if (!$products) return $result;
    // Shift times are local, while bills.created_at is UTC.
    $local = new DateTimeZone('Asia/Ho_Chi_Minh');
    $utc = new DateTimeZone('UTC');
    $start = new DateTimeImmutable($date.' 00:00:00', $local);
    $startUtc = $start->setTimezone($utc)->format('Y-m-d H:i:s');
    $endUtc = $start->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s');
    $closeUtc = (new DateTimeImmutable($closedAt, $local))->setTimezone($utc)->format('Y-m-d H:i:s');
    $codes = array_map(fn($product) => strtolower($product['code']),$products);
    $placeholders = implode(',',array_fill(0,count($codes),'?'));
    $query = $pdo->prepare("SELECT LOWER(i.menu_id) AS code,SUM(i.quantity) AS quantity
        FROM bill_items i JOIN bills b ON b.id=i.bill_id
        WHERE b.store_id=? AND b.status='completed' AND b.created_at>=? AND b.created_at<? AND b.created_at<=?
        AND LOWER(i.menu_id) IN ($placeholders) GROUP BY LOWER(i.menu_id)");
    $query->execute([$storeId,$startUtc,$endUtc,$closeUtc,...$codes]);
    $quantities = array_column($query->fetchAll(PDO::FETCH_ASSOC),'quantity','code');
    foreach ($products as $product) $result['items'][] = $product + ['quantity'=>(float)($quantities[strtolower($product['code'])] ?? 0)];
    return $result;
}

function shift_report_products_save(PDO $pdo, string $storeId, string $shiftId, array $report): void
{
    // Schema is initialized before the close transaction, because MySQL DDL commits transactions.
    $sql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'
        ? 'INSERT INTO shift_product_report_snapshots(shift_id,store_id,report_json) VALUES(?,?,?) ON CONFLICT(shift_id) DO NOTHING'
        : 'INSERT IGNORE INTO shift_product_report_snapshots(shift_id,store_id,report_json) VALUES(?,?,?)';
    $pdo->prepare($sql)->execute([$shiftId,$storeId,json_encode($report,JSON_UNESCAPED_UNICODE|JSON_PRESERVE_ZERO_FRACTION|JSON_THROW_ON_ERROR)]);
}

function shift_report_products_saved(PDO $pdo, string $storeId, string $shiftId): ?array
{
    $query = $pdo->prepare('SELECT report_json FROM shift_product_report_snapshots WHERE shift_id=? AND store_id=?');
    $query->execute([$shiftId,$storeId]);
    $json = $query->fetchColumn();
    return $json === false ? null : json_decode($json,true,512,JSON_THROW_ON_ERROR);
}
