<?php

declare(strict_types=1);

function revenue_access_schema(PDO $p): void
{
    $p->exec('CREATE TABLE IF NOT EXISTS revenue_access_config (id INTEGER PRIMARY KEY, code_hash VARCHAR(255) NOT NULL, version VARCHAR(32) NOT NULL)');
    $p->exec('CREATE TABLE IF NOT EXISTS revenue_access_tokens (token_hash VARCHAR(64) PRIMARY KEY, version VARCHAR(32) NOT NULL)');
    $p->exec('CREATE TABLE IF NOT EXISTS revenue_access_attempts (attempt_key VARCHAR(64) PRIMARY KEY, attempts INTEGER NOT NULL, expires_at BIGINT NOT NULL)');
    $p->exec('CREATE TABLE IF NOT EXISTS revenue_access_links (id INTEGER PRIMARY KEY, link_hash VARCHAR(64) NOT NULL, version VARCHAR(32) NOT NULL)');
    $p->exec('CREATE TABLE IF NOT EXISTS revenue_access_counters (scope_key VARCHAR(191) PRIMARY KEY, source VARCHAR(32) NOT NULL, store_id VARCHAR(128) NOT NULL, code_hash VARCHAR(255) NOT NULL, version VARCHAR(32) NOT NULL)');
    $p->exec('CREATE TABLE IF NOT EXISTS revenue_access_counter_links (link_hash VARCHAR(64) PRIMARY KEY, version VARCHAR(32) NOT NULL)');
    $p->exec('CREATE TABLE IF NOT EXISTS revenue_access_lock (id INTEGER PRIMARY KEY)');
    $p->exec($p->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
        ? 'INSERT OR IGNORE INTO revenue_access_lock(id) VALUES(1)'
        : 'INSERT IGNORE INTO revenue_access_lock(id) VALUES(1)');
}

/** Serialize code changes so two scopes cannot concurrently claim the same code. */
function revenue_access_begin_change(PDO $p): void
{
    $p->beginTransaction();
    if ($p->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        $p->exec('UPDATE revenue_access_lock SET id=id WHERE id=1');
    } else {
        $p->query('SELECT id FROM revenue_access_lock WHERE id=1 FOR UPDATE')->fetchColumn();
    }
}

function revenue_access_unique_code(PDO $p, string $code, ?string $except = null): void
{
    $rows = $p->query("SELECT 'master' AS scope_key, code_hash FROM revenue_access_config UNION ALL SELECT scope_key,code_hash FROM revenue_access_counters")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $row) {
        if ($row['scope_key'] !== $except && password_verify($code, $row['code_hash'])) {
            throw new InvalidArgumentException('Mã đã được dùng cho phạm vi khác. Vui lòng chọn mã khác.');
        }
    }
}

function revenue_access_generate_counter(PDO $p, string $source, string $store, ?string $custom = null, bool $asLink = false): string
{
    revenue_access_schema($p);
    if (!in_array($source, ['tnservice', 'mohomestay'], true) || ($source === 'tnservice' && ($store === '' || $store === 'all')) || strlen($store) > 128) {
        throw new InvalidArgumentException('Quầy không hợp lệ.');
    }
    $key = $source . ':' . $store;
    $code = $asLink ? strtr(base64_encode(random_bytes(12)), '+/', '-_') : ($custom === null ? implode('-', str_split(strtoupper(bin2hex(random_bytes(8))), 4)) : trim($custom));
    if (strlen($code) < 6 || strlen($code) > 64) throw new InvalidArgumentException('Mã cần từ 6 đến 64 ký tự.');
    $sql = $p->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
        ? 'INSERT INTO revenue_access_counters VALUES(?,?,?,?,?) ON CONFLICT(scope_key) DO UPDATE SET code_hash=excluded.code_hash,version=excluded.version'
        : 'INSERT INTO revenue_access_counters VALUES(?,?,?,?,?) ON DUPLICATE KEY UPDATE code_hash=VALUES(code_hash),version=VALUES(version)';
    try {
        revenue_access_begin_change($p);
        revenue_access_unique_code($p, $code, $key);
        $version = bin2hex(random_bytes(16));
        $p->prepare($sql)->execute([$key, $source, $store, password_hash($code, PASSWORD_DEFAULT), $version]);
        $p->exec('DELETE FROM revenue_access_counter_links WHERE version NOT IN (SELECT version FROM revenue_access_counters)');
        if ($asLink) $p->prepare('INSERT INTO revenue_access_counter_links(link_hash,version) VALUES(?,?)')->execute([hash('sha256', $code), $version]);
        $p->commit();
    } catch (Throwable $error) {
        if ($p->inTransaction()) $p->rollBack();
        throw $error;
    }
    return $code;
}

function revenue_access_revoke_counter(PDO $p, string $source, string $store): void
{
    $p->prepare('DELETE FROM revenue_access_counters WHERE scope_key=?')->execute([$source . ':' . $store]);
}

/** Read validity and scope atomically so rotation can never broaden access. */
function revenue_access_context(PDO $p, string $token): ?array
{
    if (!preg_match('/^[a-f0-9]{64}$/D', $token)) return null;
    $s = $p->prepare("SELECT c.source,c.store_id FROM revenue_access_tokens t JOIN (
        SELECT source,store_id,version FROM revenue_access_counters
        UNION ALL SELECT '' AS source,'' AS store_id,version FROM revenue_access_config WHERE id=1
        UNION ALL SELECT '' AS source,'' AS store_id,version FROM revenue_access_links WHERE id=1
    ) c ON c.version=t.version WHERE t.token_hash=?");
    $s->execute([hash('sha256', $token)]);
    $context = $s->fetch(PDO::FETCH_ASSOC);
    return $context ?: null;
}

/** Null means master access. Invalid or revoked tokens fail closed. */
function revenue_access_scope(PDO $p, string $token): ?array
{
    $context = revenue_access_context($p, $token);
    if ($context === null) throw new RuntimeException('Vui lòng nhập lại mã xem doanh thu.', 403);
    return $context['source'] === '' ? null : ['source' => $context['source'], 'store' => $context['store_id']];
}

function revenue_access_filter(PDO $p, string $token, string $source, string $store): array
{
    if (!revenue_access_valid($p, $token)) throw new RuntimeException('Vui lòng nhập lại mã xem doanh thu.', 403);
    $scope = revenue_access_scope($p, $token);
    if ($scope === null) return [$source, $store];
    if ($source !== $scope['source'] || ($store !== 'all' && $store !== $scope['store'])) {
        throw new RuntimeException('Mã này chỉ được xem doanh thu quầy được chia sẻ.', 403);
    }
    return [$scope['source'], $scope['store']];
}

/** Only the admin generation endpoint calls this. The code is returned once. */
function revenue_access_generate(PDO $p, ?string $customCode = null): string
{
    revenue_access_schema($p);
    $code = $customCode === null ? implode('-', str_split(strtoupper(bin2hex(random_bytes(8))), 4)) : trim($customCode);
    if (strlen($code) < 6 || strlen($code) > 64) throw new InvalidArgumentException('Mã cần từ 6 đến 64 ký tự.');
    $hash = password_hash($code, PASSWORD_DEFAULT);
    $version = bin2hex(random_bytes(16));
    $sql = $p->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
        ? 'INSERT INTO revenue_access_config(id,code_hash,version) VALUES(1,?,?) ON CONFLICT(id) DO UPDATE SET code_hash=excluded.code_hash,version=excluded.version'
        : 'INSERT INTO revenue_access_config(id,code_hash,version) VALUES(1,?,?) ON DUPLICATE KEY UPDATE code_hash=VALUES(code_hash),version=VALUES(version)';
    try {
        revenue_access_begin_change($p);
        revenue_access_unique_code($p, $code, 'master');
        $p->prepare($sql)->execute([$hash, $version]);
        $p->exec('DELETE FROM revenue_access_tokens WHERE version NOT IN (SELECT version FROM revenue_access_counters)');
        $p->exec('DELETE FROM revenue_access_links');
        $p->commit();
    } catch (Throwable $e) {
        if ($p->inTransaction()) $p->rollBack();
        throw $e;
    }
    return $code;
}

function revenue_access_valid(PDO $p, string $token): bool
{
    return revenue_access_context($p, $token) !== null;
}

function revenue_access_unlock(PDO $p, string $code, string $client, ?int $now = null): string
{
    $now = $now ?? time();
    $configs = $p->query('SELECT code_hash,version FROM revenue_access_config WHERE id=1 UNION ALL SELECT code_hash,version FROM revenue_access_counters')->fetchAll(PDO::FETCH_ASSOC);
    if (!$configs) throw new RuntimeException('Chưa có mã xem doanh thu. Liên hệ người quản lý để tạo mã.', 503);
    revenue_access_throttle($p, $client, $now);
    foreach ($configs as $config) {
        if (strlen($code) <= 64 && password_verify(trim($code), $config['code_hash'])) {
            return revenue_access_issue_token($p, $config['version']);
        }
    }
    throw new RuntimeException('Mã xem doanh thu không đúng.', 403);
}

function revenue_access_throttle(PDO $p, string $client, int $now): void
{
    $key = hash('sha256', $client . '|' . (string)intdiv($now, 900));
    $p->prepare('DELETE FROM revenue_access_attempts WHERE expires_at<=?')->execute([$now]);
    $sql = $p->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
        ? 'INSERT INTO revenue_access_attempts(attempt_key,attempts,expires_at) VALUES(?,1,?) ON CONFLICT(attempt_key) DO UPDATE SET attempts=attempts+1'
        : 'INSERT INTO revenue_access_attempts(attempt_key,attempts,expires_at) VALUES(?,1,?) ON DUPLICATE KEY UPDATE attempts=attempts+1';
    $p->prepare($sql)->execute([$key, (intdiv($now, 900) + 1) * 900]);
    $s = $p->prepare('SELECT attempts FROM revenue_access_attempts WHERE attempt_key=?');
    $s->execute([$key]);
    if ((int)$s->fetchColumn() > 10) throw new RuntimeException('Bạn đã nhập quá nhiều lần. Vui lòng thử lại sau 15 phút.', 429);
}

function revenue_access_issue_token(PDO $p, string $version): string
{
    $token = bin2hex(random_bytes(32));
    $p->prepare('INSERT INTO revenue_access_tokens(token_hash,version) VALUES(?,?)')->execute([hash('sha256', $token), $version]);
    return $token;
}

/** Returned once to the admin. Rotating a link preserves sessions opened using the code. */
function revenue_access_generate_link(PDO $p): string
{
    revenue_access_schema($p);
    $link = strtr(base64_encode(random_bytes(12)), '+/', '-_');
    $version = bin2hex(random_bytes(16));
    $sql = $p->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
        ? 'INSERT INTO revenue_access_links(id,link_hash,version) VALUES(1,?,?) ON CONFLICT(id) DO UPDATE SET link_hash=excluded.link_hash,version=excluded.version'
        : 'INSERT INTO revenue_access_links(id,link_hash,version) VALUES(1,?,?) ON DUPLICATE KEY UPDATE link_hash=VALUES(link_hash),version=VALUES(version)';
    // A single atomic update revokes both the previous link and its browser tokens.
    $p->prepare($sql)->execute([hash('sha256', $link), $version]);
    return $link;
}

function revenue_access_unlock_link(PDO $p, string $link, string $client, ?int $now = null): string
{
    revenue_access_throttle($p, 'link|' . $client, $now ?? time());
    if (!preg_match('/^[A-Za-z0-9_-]{16}$/D', $link)) {
        throw new RuntimeException('Link xem doanh thu không hợp lệ hoặc đã được thay mới.', 403);
    }
    $s = $p->prepare('SELECT version FROM revenue_access_links WHERE id=1 AND link_hash=? UNION ALL SELECT l.version FROM revenue_access_counter_links l JOIN revenue_access_counters c ON c.version=l.version WHERE l.link_hash=?');
    $digest = hash('sha256', $link);
    $s->execute([$digest, $digest]);
    $version = $s->fetchColumn();
    if ($version === false) throw new RuntimeException('Link xem doanh thu không hợp lệ hoặc đã được thay mới.', 403);
    return revenue_access_issue_token($p, (string)$version);
}

function revenue_access_request_token(): string
{
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    return preg_match('/^Bearer ([a-f0-9]{64})$/D', $header, $match) ? $match[1] : '';
}

function revenue_access_require(PDO $p): void
{
    revenue_access_schema($p);
    if (!revenue_access_valid($p, revenue_access_request_token())) {
        respond_error('Vui lòng nhập mã xem doanh thu.', 403, ['code' => 'REVENUE_LOCKED']);
    }
}
