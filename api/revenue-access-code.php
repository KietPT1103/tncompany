<?php

declare(strict_types=1);
require_once __DIR__ . '/_lib/bootstrap.php';
require_once __DIR__ . '/_lib/auth.php';
require_once __DIR__ . '/_lib/revenue_access.php';
auth_require(['admin']);
header('Cache-Control: no-store');
try {
    $p = db();
    revenue_access_schema($p);
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($method === 'GET') {
        require_once __DIR__ . '/_lib/stores.php';
        stores_ensure_schema($p);
        $stores = $p->query('SELECT id,name FROM stores WHERE show_in_revenue=1 AND deleted_at IS NULL ORDER BY name')->fetchAll(PDO::FETCH_ASSOC);
        $scopes = array_map(fn($store) => ['source' => 'tnservice', 'store' => $store['id'], 'name' => $store['name']], $stores);
        $scopes[] = ['source' => 'mohomestay', 'store' => 'all', 'name' => 'Mơ 1'];
        $scopes[] = ['source' => 'mohomestay', 'store' => 'branch-2', 'name' => 'Mơ 2'];
        $active = $p->query('SELECT scope_key FROM revenue_access_counters')->fetchAll(PDO::FETCH_COLUMN);
        foreach ($scopes as &$scope) $scope['active'] = in_array($scope['source'] . ':' . $scope['store'], $active, true);
        unset($scope);
        respond_ok(['scopes' => $scopes]);
    }
    if ($method !== 'POST') respond_error('Method not allowed', 405);
    $body = read_json_body();
    if (isset($body['scope'])) {
        $scope = $body['scope'];
        if (!is_array($scope) || !isset($scope['source'], $scope['store']) || !is_string($scope['source']) || !is_string($scope['store'])) throw new InvalidArgumentException('Quầy không hợp lệ.');
        if (($body['action'] ?? '') === 'revoke') {
            revenue_access_revoke_counter($p, $scope['source'], $scope['store']);
            respond_ok(['revoked' => true]);
        }
        if (isset($body['action']) && $body['action'] !== 'link') throw new InvalidArgumentException('Thao tác không hợp lệ.');
        if ($scope['source'] === 'tnservice') {
            require_once __DIR__ . '/_lib/stores.php';
            stores_ensure_schema($p);
            $s = $p->prepare('SELECT id FROM stores WHERE id=? AND show_in_revenue=1 AND deleted_at IS NULL');
            $s->execute([$scope['store']]);
            if (!$s->fetchColumn()) throw new InvalidArgumentException('Quầy không hợp lệ.');
        } elseif ($scope['source'] !== 'mohomestay' || !in_array($scope['store'], ['all', 'branch-2'], true)) throw new InvalidArgumentException('Quầy không hợp lệ.');
        if (isset($body['code']) && !is_string($body['code'])) throw new InvalidArgumentException('Mã không hợp lệ.');
        if (($body['action'] ?? '') === 'link') respond_ok(['path' => '/d/' . revenue_access_generate_counter($p, $scope['source'], $scope['store'], null, true)]);
        respond_ok(['code' => revenue_access_generate_counter($p, $scope['source'], $scope['store'], $body['code'] ?? null)]);
    }
    if (($body['action'] ?? null) === 'link') {
        respond_ok(['path' => '/d/' . revenue_access_generate_link(db())]);
    }
    if (isset($body['code']) && !is_string($body['code'])) throw new InvalidArgumentException('Mã không hợp lệ.');
    respond_ok(['code' => revenue_access_generate(db(), $body['code'] ?? null)]);
} catch (InvalidArgumentException $e) {
    respond_error($e->getMessage(), 422);
} catch (Throwable $e) {
    respond_error('Chưa tạo được mã. Thử lại sau.', 502);
}
