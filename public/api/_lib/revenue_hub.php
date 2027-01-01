<?php

declare(strict_types=1);
require_once __DIR__.'/vietnam_time.php';

function revenue_dates(string $from, string $to): array
{
    $zone = new DateTimeZone('Asia/Ho_Chi_Minh');
    $start = DateTimeImmutable::createFromFormat('!Y-m-d', $from, $zone);
    $end = DateTimeImmutable::createFromFormat('!Y-m-d', $to, $zone);
    if (!$start || !$end || $start->format('Y-m-d') !== $from || $end->format('Y-m-d') !== $to
        || $end < $start || $start->diff($end)->days > 92) {
        throw new InvalidArgumentException('Chọn khoảng ngày hợp lệ, tối đa 93 ngày.');
    }
    return [$start, $end->modify('+1 day')];
}

function revenue_empty(): array
{
    return array_fill_keys(['revenue', 'cash', 'transfer', 'expense', 'income', 'cups', 'bakery', 'bills'], 0.0);
}

function revenue_category(string $name): string
{
    $value = mb_strtolower(trim($name));
    return strtr($value, [
        'à'=>'a','á'=>'a','ả'=>'a','ã'=>'a','ạ'=>'a','ă'=>'a','ằ'=>'a','ắ'=>'a','ẳ'=>'a','ẵ'=>'a','ặ'=>'a',
        'â'=>'a','ầ'=>'a','ấ'=>'a','ẩ'=>'a','ẫ'=>'a','ậ'=>'a','è'=>'e','é'=>'e','ẻ'=>'e','ẽ'=>'e','ẹ'=>'e',
        'ê'=>'e','ề'=>'e','ế'=>'e','ể'=>'e','ễ'=>'e','ệ'=>'e','ì'=>'i','í'=>'i','ỉ'=>'i','ĩ'=>'i','ị'=>'i',
        'ò'=>'o','ó'=>'o','ỏ'=>'o','õ'=>'o','ọ'=>'o','ô'=>'o','ồ'=>'o','ố'=>'o','ổ'=>'o','ỗ'=>'o','ộ'=>'o',
        'ơ'=>'o','ờ'=>'o','ớ'=>'o','ở'=>'o','ỡ'=>'o','ợ'=>'o','ù'=>'u','ú'=>'u','ủ'=>'u','ũ'=>'u','ụ'=>'u',
        'ư'=>'u','ừ'=>'u','ứ'=>'u','ử'=>'u','ữ'=>'u','ự'=>'u','ỳ'=>'y','ý'=>'y','ỷ'=>'y','ỹ'=>'y','ỵ'=>'y',
    ]);
}

function revenue_tn(PDO $pdo, string $from, string $to, string $store): array
{
    [$start, $end] = revenue_dates($from, $to);
    require_once __DIR__ . '/stores.php';
    stores_ensure_schema($pdo);
    $stores = $pdo->query('SELECT id,name FROM stores WHERE show_in_revenue=1 AND deleted_at IS NULL ORDER BY name')->fetchAll();
    if ($store !== 'all' && !in_array($store, array_column($stores, 'id'), true)) {
        throw new InvalidArgumentException('Quầy không hợp lệ.');
    }
    $days = [];
    for ($date = $start; $date < $end; $date = $date->modify('+1 day')) {
        $shifts = [];
        foreach (['shift_1', 'shift_2', 'shift_3', 'single', 'unassigned'] as $type) {
            $shifts[$type] = revenue_empty();
        }
        $key = $date->format('Y-m-d');
        $days[$key] = ['date' => $key, 'totals' => revenue_empty(), 'shifts' => $shifts];
    }
    $params = [$start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s')];
    $billDay = vn_sql_day($pdo, 'b.created_at');
    $filter = 'b.created_at>=? AND b.created_at<?';
    if ($store === 'all') {
        $ids = array_column($stores, 'id');
        $filter .= $ids ? ' AND b.store_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')' : ' AND 1=0';
        array_push($params, ...$ids);
    } else {
        $filter .= ' AND b.store_id=?';
        $params[] = $store;
    }
    $billParams = $params;
    [$billParams[0], $billParams[1]] = vn_utc_range($from, $to);
    $shift = "COALESCE(s.shift_type,'unassigned')";
    $sessionsExist=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'
        ? (bool)$pdo->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='takeaway_shift_sessions'")->fetchColumn()
        : (bool)$pdo->query("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='takeaway_shift_sessions'")->fetchColumn();
    $sessionJoin=$sessionsExist ? ' LEFT JOIN takeaway_shift_sessions ts ON ts.shift_id=s.id ' : '';
    if ($sessionsExist) {
        $numberLabel=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite' ? "'shift_' || ts.shift_number" : "CONCAT('shift_',ts.shift_number)";
        $shift="CASE WHEN ts.shift_number IS NOT NULL THEN $numberLabel ELSE $shift END";
    }
    $join = ' LEFT JOIN cashier_shifts s ON s.id=b.shift_id AND s.store_id=b.store_id ';
    $join .= $sessionJoin;
    $openedFilter = 's.opened_at>=? AND s.opened_at<?';
    $openedParams = [$start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s')];
    $openedStores = $store === 'all' ? array_column($stores, 'id') : [$store];
    $openedFilter .= $openedStores ? ' AND s.store_id IN (' . implode(',', array_fill(0, count($openedStores), '?')) . ')' : ' AND 1=0';
    array_push($openedParams, ...$openedStores);
    $opened = $pdo->prepare("SELECT DATE(s.opened_at) AS day,$shift AS shift_type FROM cashier_shifts s $sessionJoin WHERE $openedFilter");
    $opened->execute($openedParams);
    foreach ($opened->fetchAll() as $row) {
        $days[$row['day']]['openedShifts'][] = $row['shift_type'];
        $days[$row['day']]['shifts'][$row['shift_type']] ??= revenue_empty();
    }
    $statement = $pdo->prepare("SELECT $billDay AS day,$shift AS shift_type,
        SUM(b.total) AS revenue,COUNT(*) AS bills,
        SUM(CASE WHEN b.payment_method='transfer' THEN b.total ELSE 0 END) AS transfer,
        SUM(CASE WHEN b.payment_method='transfer' THEN 0 ELSE b.total END) AS cash
        FROM bills b $join WHERE $filter AND b.status='completed' GROUP BY $billDay,$shift");
    $statement->execute($billParams);
    foreach ($statement->fetchAll() as $row) {
        $days[$row['day']]['shifts'][$row['shift_type']] ??= revenue_empty();
        foreach (['revenue', 'bills', 'transfer', 'cash'] as $key) {
            $days[$row['day']]['shifts'][$row['shift_type']][$key] += (float)$row[$key];
        }
    }
    $statement = $pdo->prepare("SELECT $billDay AS day,$shift AS shift_type,c.name AS category,
        c.counts_as_cup AS category_cup,i.counts_as_cup,SUM(i.quantity) AS quantity
        FROM bill_items i JOIN bills b ON b.id=i.bill_id $join
        LEFT JOIN products p ON p.product_code=i.menu_id AND p.store_id=b.store_id
        LEFT JOIN categories c ON c.id=p.category_id
        WHERE $filter AND b.status='completed' AND i.quantity>0
        GROUP BY $billDay,$shift,c.name,c.counts_as_cup,i.counts_as_cup");
    $statement->execute($billParams);
    foreach ($statement->fetchAll() as $row) {
        $name = revenue_category((string)($row['category'] ?? ''));
        $bakery = $name === 'banh';
        $legacyCup = $name !== '';
        foreach (['banh', 'topping', 'do an', 'mon an', 'thuc an'] as $prefix) {
            if ($name === $prefix || str_starts_with($name, $prefix . ' ')) $legacyCup = false;
        }
        $cup = $row['counts_as_cup'] !== null ? (bool)$row['counts_as_cup']
            : ($row['category_cup'] !== null ? (bool)$row['category_cup'] : $legacyCup);
        if ($bakery) $days[$row['day']]['shifts'][$row['shift_type']]['bakery'] += (float)$row['quantity'];
        if ($cup) $days[$row['day']]['shifts'][$row['shift_type']]['cups'] += (float)$row['quantity'];
    }
    $voucherFilter = 'v.happened_at>=? AND v.happened_at<?';
    if ($store !== 'all') $voucherFilter .= ' AND v.store_id=?';
    else $voucherFilter .= $ids ? ' AND v.store_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')' : ' AND 1=0';
    $statement = $pdo->prepare("SELECT DATE(v.happened_at) AS day,$shift AS shift_type,
        v.voucher_type,SUM(v.amount) AS amount FROM cash_vouchers v
        LEFT JOIN cashier_shifts s ON s.id=v.shift_id AND s.store_id=v.store_id
        $sessionJoin
        WHERE $voucherFilter AND v.cancelled_at IS NULL AND v.include_in_cash_flow=1
        GROUP BY DATE(v.happened_at),$shift,v.voucher_type");
    $statement->execute($params);
    foreach ($statement->fetchAll() as $row) {
        if (in_array($row['voucher_type'], ['income', 'expense'], true)) {
            $days[$row['day']]['shifts'][$row['shift_type']] ??= revenue_empty();
            $days[$row['day']]['shifts'][$row['shift_type']][$row['voucher_type']] += (float)$row['amount'];
        }
    }
    $tickets = [];
    if (in_array('farm', $store === 'all' ? array_column($stores, 'id') : [$store], true)) {
        $statement = $pdo->prepare("SELECT i.menu_id, i.name, c.name AS category, SUM(i.quantity) AS quantity
            FROM bill_items i JOIN bills b ON b.id=i.bill_id
            LEFT JOIN products p ON p.product_code=i.menu_id AND p.store_id=b.store_id
            LEFT JOIN categories c ON c.id=p.category_id
            WHERE $filter AND b.store_id='farm' AND b.status='completed' AND i.quantity>0
            GROUP BY i.menu_id,i.name,c.name ORDER BY i.name");
        $statement->execute($billParams);
        foreach ($statement->fetchAll() as $row) {
            // Historical bills retain names even when their product/category link changes.
            $category = preg_replace('/\p{M}+/u', '', revenue_category((string)($row['category'] ?? '')));
            $itemName = preg_replace('/\p{M}+/u', '', revenue_category((string)$row['name']));
            if (!preg_match('/^ve\s+farm$/u', $category)
                && !preg_match('/^(?:ve(?:\s|$)|cuoi\s+ngua(?:\s|$))/u', $itemName)) continue;
            $code = (string)$row['menu_id'];
            $tickets[$code] ??= ['code' => $code, 'name' => (string)$row['name'], 'quantity' => 0.0];
            $tickets[$code]['quantity'] += (float)$row['quantity'];
        }
    }
    $totals = revenue_empty();
    foreach ($days as &$day) {
        foreach ($day['shifts'] as $metrics) {
            foreach ($metrics as $key => $value) $day['totals'][$key] += $value;
        }
        foreach ($day['totals'] as $key => $value) $totals[$key] += $value;
    }
    unset($day);
    return ['version' => 1, 'source' => 'tnservice', 'from' => $from, 'to' => $to,
        'updatedAt' => gmdate(DATE_ATOM), 'totals' => $totals, 'tickets' => array_values($tickets), 'days' => array_reverse(array_values($days)), 'stores' => $stores];
}

// Adding a source requires an explicit server allowlist entry and a frontend renderer.
function revenue_providers(): array
{
    return [
        'tnservice' => static function(PDO $pdo, string $from, string $to, string $store): array {
            $report = revenue_tn($pdo, $from, $to, $store);
            require_once __DIR__ . '/revenue_cashflow.php';
            $storeIds = $store === 'all' ? array_column($report['stores'], 'id') : [$store];
            $report['cashflow'] = revenue_cashflow($pdo, $from, $to, $storeIds);
            return $report;
        },
        'mohomestay' => static fn(PDO $pdo, string $from, string $to, string $store): array => revenue_mo($from, $to, $store),
    ];
}

function revenue_mo(string $from, string $to, string $store = 'all'): array
{
    revenue_dates($from, $to);
    $base = rtrim(trim((string)getenv('REVENUE_MO_URL')), '/');
    $branch = $store === 'branch-2' ? 2 : 1;
    $key = trim((string)getenv($branch === 2 ? 'REVENUE_MO_BRANCH2_KEY' : 'REVENUE_MO_KEY'));
    if ($base === '' || strlen($key) < 32) throw new LogicException("Mơ $branch chưa được cấu hình kết nối doanh thu.");
    $url = parse_url($base);
    $local = in_array($url['host'] ?? '', ['127.0.0.1', 'localhost'], true)
        && strtolower((string)getenv('APP_ENV')) === 'local';
    if (!is_array($url) || isset($url['user']) || isset($url['pass']) || isset($url['query']) || isset($url['fragment'])
        || (($url['scheme'] ?? '') !== 'https' && !($local && ($url['scheme'] ?? '') === 'http'))) {
        throw new LogicException('Cấu hình MoHomestay không hợp lệ.');
    }
    $prefix = $branch === 2 ? '/chi-nhanh/2' : '';
    $handle = curl_init($base . $prefix . '/api/integration/revenue?' . http_build_query(['from' => $from, 'to' => $to]));
    curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 10, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HTTPHEADER => ['Accept: application/json', 'X-Revenue-Key: ' . $key]]);
    $body = curl_exec($handle);
    $status = (int)curl_getinfo($handle, CURLINFO_HTTP_CODE);
    curl_close($handle);
    if ($status === 401 || $status === 403) {
        throw new LogicException("Mơ $branch từ chối kết nối. Vui lòng kiểm tra khóa doanh thu của chi nhánh.");
    }
    $result = is_string($body) ? json_decode($body, true) : null;
    if ($status !== 200 || !is_array($result) || ($result['version'] ?? null) !== 1
        || ($result['branchId'] ?? 1) !== $branch
        || ($result['source'] ?? '') !== 'mohomestay' || ($result['from'] ?? '') !== $from
        || ($result['to'] ?? '') !== $to || !is_array($result['totals'] ?? null) || !is_array($result['days'] ?? null)) {
        throw new RuntimeException('Chưa tải được MoHomestay.');
    }
    return $result;
}
