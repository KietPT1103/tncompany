<?php

declare(strict_types=1);

require_once __DIR__ . '/_lib/bootstrap.php';
require_once __DIR__ . '/_lib/db.php';
require_once __DIR__ . '/_lib/response.php';
require_once __DIR__ . '/_lib/revenue_access.php';
require_once __DIR__ . '/_lib/revenue_hub.php';

header('Cache-Control: no-store');
revenue_access_require(db());
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') respond_error('Method not allowed', 405);

try {
    foreach (['source', 'from', 'to', 'store'] as $parameter) {
        if (isset($_GET[$parameter]) && !is_string($_GET[$parameter])) {
            throw new InvalidArgumentException('Bộ lọc không hợp lệ.');
        }
    }
    $source = $_GET['source'] ?? 'tnservice';
    $from = $_GET['from'] ?? date('Y-m-d');
    $to = $_GET['to'] ?? $from;
    revenue_dates($from, $to);
    $providers = revenue_providers();
    if (!isset($providers[$source])) throw new InvalidArgumentException('Hệ thống không hợp lệ.');
    [$source, $store] = revenue_access_filter(db(), revenue_access_request_token(), $source, $_GET['store'] ?? 'all');
    $report = $providers[$source](db(), $from, $to, $store);
    if (revenue_access_scope(db(), revenue_access_request_token()) !== null && isset($report['stores'])) {
        $report['stores'] = array_values(array_filter($report['stores'], fn($item) => $item['id'] === $store));
    }
    respond_ok($report);
} catch (InvalidArgumentException $error) {
    respond_error($error->getMessage(), 422);
} catch (LogicException $error) {
    respond_error($error->getMessage(), 503);
} catch (RuntimeException $error) {
    if ($error->getCode() === 403) respond_error($error->getMessage(), 403);
    respond_error('Chưa tải được dữ liệu. Thử lại sau.', 502);
} catch (Throwable $error) {
    respond_error('Chưa tải được dữ liệu. Thử lại sau.', 502);
}
