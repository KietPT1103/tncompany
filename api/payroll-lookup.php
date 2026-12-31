<?php
declare(strict_types=1);
require_once __DIR__.'/_lib/bootstrap.php';
require_once __DIR__.'/_lib/payroll_publication.php';
paypub_schema();
$method=$_SERVER['REQUEST_METHOD'] ?? 'GET';
if($method==='GET') {
    // Only expose stores and periods with an active published snapshot, never employee lists.
    $q=db()->query('SELECT p.id,p.store_id,s.name AS store_name,pp.snapshot_json,pp.published_at FROM payroll_publications pp JOIN payrolls p ON p.id COLLATE utf8mb4_unicode_ci=pp.payroll_id COLLATE utf8mb4_unicode_ci JOIN stores s ON s.id COLLATE utf8mb4_unicode_ci=p.store_id COLLATE utf8mb4_unicode_ci WHERE pp.published_at IS NOT NULL ORDER BY pp.published_at DESC');
    $periods=[];$stores=[];
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $snapshot=json_decode($row['snapshot_json'],true); if(empty($snapshot['entries'])) continue;
        $stores[$row['store_id']]=['id'=>$row['store_id'],'name'=>$row['store_name']];
        $periods[]=['id'=>$row['id'],'storeId'=>$row['store_id'],'name'=>$snapshot['name'],'startDate'=>$snapshot['startDate'],'endDate'=>$snapshot['endDate']];
    }
    respond_ok(['stores'=>array_values($stores),'periods'=>$periods]);
}
if($method!=='POST') respond_error('Method not allowed',405);
$body=read_json_body();$code=trim((string)($body['code'] ?? ''));
if($code==='' || strlen($code)>100 || $code!==trim((string)($body['confirmCode'] ?? ''))) respond_error('Hai mã nhân viên phải trùng nhau.',422);
// Database-backed per-IP lookup throttle, independent of process/session and untrusted proxy headers.
db()->exec('CREATE TABLE IF NOT EXISTS payroll_lookup_limits (bucket CHAR(64) PRIMARY KEY, window_start BIGINT NOT NULL, attempts INT NOT NULL) ENGINE=InnoDB');
$bucket=hash('sha256',($_SERVER['REMOTE_ADDR'] ?? 'unknown')); $now=time();
db()->prepare('INSERT INTO payroll_lookup_limits(bucket,window_start,attempts) VALUES(?,?,1) ON DUPLICATE KEY UPDATE attempts=IF(window_start<? ,1,attempts+1),window_start=IF(window_start<?,VALUES(window_start),window_start)')->execute([$bucket,$now,$now-60,$now-60]);
$q=db()->prepare('SELECT attempts FROM payroll_lookup_limits WHERE bucket=?');$q->execute([$bucket]);if((int)$q->fetchColumn()>30) respond_error('Bạn tra cứu quá nhanh. Vui lòng thử lại sau một phút.',429);
$q=db()->prepare('SELECT pp.snapshot_json,pp.published_at FROM payroll_publications pp JOIN payrolls p ON p.id COLLATE utf8mb4_unicode_ci=pp.payroll_id COLLATE utf8mb4_unicode_ci WHERE pp.payroll_id=? AND p.store_id=? AND pp.published_at IS NOT NULL');
$q->execute([(string)($body['periodId'] ?? ''),(string)($body['storeId'] ?? '')]); $row=$q->fetch(PDO::FETCH_ASSOC);
if($row) {
    $snapshot=json_decode($row['snapshot_json'],true);
    foreach($snapshot['entries'] ?? [] as $entry) if(hash_equals((string)$entry['code'],$code)) {
        unset($snapshot['entries']);respond_ok(['period'=>$snapshot,'publishedAt'=>$row['published_at'],'entry'=>$entry]);
    }
}
respond_error('Không tìm thấy phiếu lương đã công bố với thông tin này.',404);
