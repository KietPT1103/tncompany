<?php
declare(strict_types=1);
require_once __DIR__.'/_lib/bootstrap.php';
require_once __DIR__.'/_lib/auth.php';
require_once __DIR__.'/_lib/payroll_publication.php';
require_once __DIR__.'/_lib/payroll_google.php';
require_once __DIR__.'/_lib/payroll_estimates.php';
$user=auth_require_permission('payroll.access');
paypub_schema();
$id=trim((string)($_GET['id'] ?? ''));
$query=db()->prepare('SELECT * FROM payrolls WHERE id=?'); $query->execute([$id]); $payroll=$query->fetch(PDO::FETCH_ASSOC);
if(!$payroll) respond_error('Không tìm thấy đợt lương.',404);
if(!in_array($user['role'] ?? '',['admin','manager'],true) && ($user['storeId'] ?? '')!==$payroll['store_id']) {
    $access=db()->prepare('SELECT 1 FROM user_store_access WHERE user_id=? AND store_id=?'); $access->execute([$user['id'],$payroll['store_id']]);
    if(!$access->fetchColumn()) respond_error('Không có quyền truy cập quầy.',403);
}
try {
    $lock=payroll_estimates_lock_store(db(),$payroll['store_id']);
    register_shutdown_function(static fn()=>payroll_estimates_unlock_store(db(),$lock));
    $query->execute([$id]); $payroll=$query->fetch(PDO::FETCH_ASSOC);
    if(!$payroll) respond_error('Đợt lương đã bị xóa.',404);
    $q=db()->prepare('SELECT * FROM payroll_entries WHERE payroll_id=? ORDER BY id'); $q->execute([$id]); $entries=$q->fetchAll(PDO::FETCH_ASSOC);
    $q=db()->prepare('SELECT * FROM employees WHERE store_id=?'); $q->execute([$payroll['store_id']]); $profiles=$q->fetchAll(PDO::FETCH_ASSOC);
    foreach($entries as &$entry) {
        $profile=null;
        foreach($profiles as $candidate) if($candidate['id']===$entry['employee_id']) {$profile=$candidate; break;}
        if(!$profile) foreach($profiles as $candidate) if(strcasecmp(trim($candidate['employee_code']),trim($entry['employee_code']))===0 || strcasecmp(trim($candidate['employee_code']),trim($entry['employee_id']))===0) {$profile=$candidate;break;}
        if($profile) $entry=paypub_hydrate($entry,$profile);
    } unset($entry);
    foreach($entries as &$entry) if(paypub_hourly($entry)) $entry['salary']=paypub_salary($entry); unset($entry);
    $q=db()->prepare('SELECT * FROM payroll_publications WHERE payroll_id=?'); $q->execute([$id]); $state=$q->fetch(PDO::FETCH_ASSOC) ?: [];
    $config=json_decode($state['config_json'] ?? 'null',true);
    $method=$_SERVER['REQUEST_METHOD'] ?? 'GET';
    if($method==='GET') {
        $email=null; try {$email=paygoogle_credentials()['client_email'];} catch(RuntimeException $e) {}
        respond_ok(['config'=>$config,'publishedAt'=>$state['published_at'] ?? null,'reconciliation'=>json_decode($state['reconciliation_json'] ?? 'null',true),'serviceEmail'=>$email]);
    }
    if($method!=='POST') respond_error('Method not allowed',405);
    $body=read_json_body(); $action=$body['action'] ?? '';
    if($action==='save') {
        $config=paypub_config($body['config'] ?? []);
        $others=db()->prepare('SELECT pp.config_json FROM payroll_publications pp JOIN payrolls p ON p.id COLLATE utf8mb4_unicode_ci=pp.payroll_id COLLATE utf8mb4_unicode_ci WHERE p.store_id<>? AND pp.config_json IS NOT NULL');
        $others->execute([$payroll['store_id']]);
        foreach($others->fetchAll(PDO::FETCH_COLUMN) as $json) {
            $other=json_decode($json,true);
            if(($other['spreadsheetId'] ?? '')===$config['spreadsheetId'] && ($other['tab'] ?? '')===$config['tab'] && ($other['prefix'] ?? '')===$config['prefix']) throw new InvalidArgumentException('Tiền tố mã này đã dùng cho quầy khác trong cùng tab. Chọn tiền tố khác.');
        }
        $q=db()->prepare('INSERT INTO payroll_publications(payroll_id,config_json) VALUES(?,?) ON DUPLICATE KEY UPDATE config_json=VALUES(config_json),fingerprint=NULL,reconciliation_json=NULL'); $q->execute([$id,paypub_json($config)]);
        respond_ok(['config'=>$config]);
    }
    if($action==='unpublish') {
        db()->prepare('UPDATE payroll_publications SET published_at=NULL,snapshot_json=NULL WHERE payroll_id=?')->execute([$id]); respond_ok();
    }
    if($action==='publish') {
        $hourly=array_values(array_filter($entries,'paypub_hourly')); if(!$hourly) throw new InvalidArgumentException('Không có nhân viên theo giờ để công bố.');
        $codes=array_column($hourly,'employee_code');
        if(in_array('',array_map('trim',$codes),true) || count(array_unique($codes))!==count($codes)) throw new InvalidArgumentException('Mã nhân viên trống hoặc trùng trong đợt lương.');
        $comparison=[];
        if($config) {
            if(($state['fingerprint'] ?? '')!==paypub_fingerprint($entries,$config)) throw new InvalidArgumentException('Dữ liệu đã thay đổi. Hãy đồng bộ và đối soát lại trước khi công bố.');
            // Re-read the Sheet immediately before publishing; do not trust an old reconciliation.
            $fresh=paygoogle_rows($config);
            $comparison=paypub_compare(paypub_plan($entries,$fresh,$config),$fresh,$config);
            foreach($comparison as $item) if($item['status']!=='matched') throw new InvalidArgumentException('Còn dòng thiếu, lỗi hoặc lệch lương trên Sheet. Kiểm tra đối soát trước khi công bố.');
        }
        $byCode=[]; foreach($comparison as $item) $byCode[$item['code']]=$item;
        $snapshot=['name'=>$payroll['name'],'startDate'=>$payroll['period_start'],'endDate'=>$payroll['period_end'],'entries'=>array_map(fn($entry)=>paypub_entry($entry,$byCode[$entry['employee_code']] ?? null),$hourly)];
        db()->prepare('INSERT INTO payroll_publications(payroll_id,snapshot_json,published_at) VALUES(?,?,NOW()) ON DUPLICATE KEY UPDATE snapshot_json=VALUES(snapshot_json),published_at=NOW()')->execute([$id,paypub_json($snapshot)]);
        respond_ok(['published'=>true]);
    }
    if(!$config) throw new InvalidArgumentException('Lưu cấu hình Sheet trước.');
    if(!in_array($action,['preview','sync','add','check','receipts','receipt'],true)) throw new InvalidArgumentException('Thao tác không hợp lệ.');
    $sheetLock='payroll-sheet:'.substr(hash('sha256',$config['spreadsheetId']),0,40);
    $q=db()->prepare('SELECT GET_LOCK(?,0)'); $q->execute([$sheetLock]); if((int)$q->fetchColumn()!==1) respond_error('Sheet đang được đồng bộ từ quầy khác. Thử lại sau.',409);
    register_shutdown_function(static function()use($sheetLock){db()->prepare('SELECT RELEASE_LOCK(?)')->execute([$sheetLock]);});
    if($action==='receipts' || $action==='receipt') {
        // Read formulas literally so a receipt formula is never overwritten as if it were a plain x.
        $rows=paygoogle_receipt_rows($config);
        if($action==='receipts') respond_ok(['items'=>paypub_receipts($entries,$rows,$config)]);
        if(!isset($body['checked']) || !is_bool($body['checked'])) throw new InvalidArgumentException('Trạng thái ký nhận không hợp lệ.');
        $item=paygoogle_write_receipt($config,$entries,$rows,(string)($body['entryId'] ?? ''),$body['checked']);
        respond_ok(['item'=>$item]);
    }
    $rows=paygoogle_rows($config); $plan=paypub_plan($entries,$rows,$config);
    if($action==='check') respond_ok(['connected'=>true,'rowCount'=>count($rows)]);
    if($action==='preview') respond_ok(['items'=>$plan,'templates'=>array_values(paygoogle_role_templates($config,$rows))]);
    if($action==='add' && isset($body['choices'])) {
        if(!is_array($body['choices'])) throw new InvalidArgumentException('Danh sách không hợp lệ.');
        $meta=paygoogle_request($config,'?fields=sheets.properties');
        $sheet=null;
        foreach($meta['sheets'] ?? [] as $candidate) if($candidate['properties']['title']===$config['tab']) $sheet=$candidate['properties'];
        if(!$sheet) throw new InvalidArgumentException('Không tìm thấy tab bảng lương.');
        $requests=paygoogle_insert_requests($config,$rows,$plan,$body['choices'],$sheet);
        db()->prepare('UPDATE payroll_publications SET fingerprint=NULL,reconciliation_json=NULL WHERE payroll_id=?')->execute([$id]);
        paygoogle_request($config,':batchUpdate','POST',['requests'=>$requests]);
        respond_ok(['added'=>count($body['choices'])]);
    }
    if($action==='add') {
        $selected=null; foreach($plan as $item) if($item['key']===($body['key'] ?? '') && $item['status']==='missing') $selected=$item;
        if(!$selected) throw new InvalidArgumentException('Nhân viên đã tồn tại hoặc mã không hợp lệ.');
        paygoogle_new_row($config,$selected,(int)($body['templateRow'] ?? 0),(int)($body['targetRow'] ?? 0),$rows);
        db()->prepare('UPDATE payroll_publications SET fingerprint=NULL,reconciliation_json=NULL WHERE payroll_id=?')->execute([$id]);
        respond_ok(['added'=>true]);
    }
    foreach($plan as $item) if(in_array($item['status'],['duplicate','error'],true)) throw new InvalidArgumentException('Có mã trống hoặc trùng. Sửa trước khi đồng bộ.');
    // Invalidate previous reconciliation before any external write, including partial failures.
    db()->prepare('UPDATE payroll_publications SET fingerprint=NULL,reconciliation_json=NULL WHERE payroll_id=?')->execute([$id]);
    paygoogle_write_hours($config,$plan);
    $fresh=paygoogle_rows($config); $comparison=paypub_compare(paypub_plan($entries,$fresh,$config),$fresh,$config);
    $result=['items'=>$comparison,'syncedAt'=>date(DATE_ATOM)];
    db()->prepare('UPDATE payroll_publications SET fingerprint=?,reconciliation_json=? WHERE payroll_id=?')->execute([paypub_fingerprint($entries,$config),paypub_json($result),$id]);
    respond_ok($result);
} catch(InvalidArgumentException $e) {respond_error($e->getMessage(),422);}
catch(RuntimeException $e) {respond_error($e->getMessage(),502);}
