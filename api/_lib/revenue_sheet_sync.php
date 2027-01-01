<?php
declare(strict_types=1);
require_once __DIR__.'/vietnam_time.php';
require_once __DIR__.'/revenue_sheets.php';
require_once __DIR__.'/takeaway_shifts.php';

function revsheet_schema(PDO $pdo): void
{
    takeaway_shifts_schema($pdo);
    $engine=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci':'';
    $pdo->exec('CREATE TABLE IF NOT EXISTS revenue_sheet_configs (
        store_id VARCHAR(32) NOT NULL, month VARCHAR(7) NOT NULL, config_json LONGTEXT NOT NULL,
        destination CHAR(64) NOT NULL UNIQUE, enabled INTEGER NOT NULL DEFAULT 1,
        PRIMARY KEY(store_id,month)
    )'.$engine);
    $pdo->exec('CREATE TABLE IF NOT EXISTS revenue_sheet_days (
        store_id VARCHAR(32) NOT NULL, business_date VARCHAR(10) NOT NULL,
        fingerprint CHAR(64) NULL, status VARCHAR(16) NOT NULL, error TEXT NULL,
        attempted_at DATETIME NULL, synced_at DATETIME NULL,
        PRIMARY KEY(store_id,business_date)
    )'.$engine);
}

/** Serialize destination changes and Google writes, including manual and cron runs. */
function revsheet_lock(PDO $pdo): void
{
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql') return;
    if ((int)$pdo->query("SELECT GET_LOCK('revenue_sheets_sync',0)")->fetchColumn()!==1) throw new RuntimeException('Đang có lượt đồng bộ Sheet khác. Vui lòng thử lại sau.');
}
function revsheet_unlock(PDO $pdo): void
{
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql') $pdo->query("SELECT RELEASE_LOCK('revenue_sheets_sync')");
}

function revsheet_save(PDO $pdo,string $store,array $config,bool $enabled=true): void
{
    $config=revsheet_config($config);
    revsheet_lock($pdo);
    try {
        $destination=hash('sha256',$config['spreadsheetId'].'|'.$config['tab']);
        $q=$pdo->prepare('SELECT store_id,month FROM revenue_sheet_configs WHERE destination=?');$q->execute([$destination]);
        $other=$q->fetch();
        if ($other && ($other['store_id']!==$store || $other['month']!==$config['month'])) throw new InvalidArgumentException('Tab này đã được liên kết với quầy/tháng khác. Mỗi quầy và tháng cần một tab riêng.');
        $q=$pdo->prepare('SELECT config_json FROM revenue_sheet_configs WHERE store_id=? AND month=?');$q->execute([$store,$config['month']]);
        $previous=$q->fetchColumn();
        $json=json_encode($config,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        $fields='config_json=VALUES(config_json),destination=VALUES(destination),enabled=VALUES(enabled)';
        $sql='INSERT INTO revenue_sheet_configs(store_id,month,config_json,destination,enabled) VALUES(?,?,?,?,?)';
        $sql.=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' ON DUPLICATE KEY UPDATE '.$fields:' ON CONFLICT(store_id,month) DO UPDATE SET config_json=excluded.config_json,destination=excluded.destination,enabled=excluded.enabled';
        $pdo->prepare($sql)->execute([$store,$config['month'],$json,$destination,(int)$enabled]);
        // A destination change must never inherit an old success marker.
        if ($previous!==$json) $pdo->prepare("UPDATE revenue_sheet_days SET status='pending',fingerprint=NULL,error=NULL WHERE store_id=? AND business_date LIKE ?")->execute([$store,$config['month'].'-%']);
    } finally { revsheet_unlock($pdo); }
}

function revsheet_load_days(PDO $pdo,string $store,string $month): array
{
    $start=$month.'-01';$end=(new DateTimeImmutable($start))->modify('+1 month')->format('Y-m-d');
    $filter='s.store_id=? AND ((t.shift_id IS NOT NULL AND c.business_date>=? AND c.business_date<?) OR (t.shift_id IS NULL AND s.opened_at>=? AND s.opened_at<?))';
    $params=[$store,$start,$end,$start.' 00:00:00',$end.' 00:00:00'];
    $join=' FROM cashier_shifts s LEFT JOIN takeaway_shift_sessions t ON t.shift_id=s.id AND t.store_id=s.store_id LEFT JOIN takeaway_business_cycles c ON c.id=t.cycle_id AND c.store_id=s.store_id ';
    // A short consistent snapshot keeps the three transaction sources aligned; no HTTP inside it.
    $pdo->beginTransaction();
    try {
        $q=$pdo->prepare('SELECT s.*,t.cycle_id,c.business_date,c.closed_at AS cycle_closed_at'.$join.'WHERE '.$filter.' ORDER BY s.opened_at,s.id');$q->execute($params);$shifts=$q->fetchAll();
        $q=$pdo->prepare('SELECT b.*'.$join.'JOIN bills b ON b.shift_id=s.id AND b.store_id=s.store_id WHERE '.$filter);$q->execute($params);$bills=$q->fetchAll();
        $q=$pdo->prepare('SELECT v.*'.$join.'JOIN cash_vouchers v ON v.shift_id=s.id AND v.store_id=s.store_id WHERE '.$filter);$q->execute($params);$vouchers=$q->fetchAll();
        $orphanParams=[$store,$start.' 00:00:00',$end.' 00:00:00'];
        $billDay=vn_sql_day($pdo,'b.created_at');
        $q=$pdo->prepare('SELECT b.*,'.$billDay.' AS transaction_date FROM bills b LEFT JOIN cashier_shifts s ON s.id=b.shift_id AND s.store_id=b.store_id WHERE b.store_id=? AND b.created_at>=? AND b.created_at<? AND s.id IS NULL');$q->execute([$store,vn_to_utc($start),vn_to_utc($end)]);$unassignedBills=$q->fetchAll();
        $q=$pdo->prepare('SELECT v.*,SUBSTR(v.happened_at,1,10) AS transaction_date FROM cash_vouchers v LEFT JOIN cashier_shifts s ON s.id=v.shift_id AND s.store_id=v.store_id WHERE v.store_id=? AND v.happened_at>=? AND v.happened_at<? AND s.id IS NULL');$q->execute($orphanParams);$unassignedVouchers=$q->fetchAll();
        $pdo->commit();
    } catch (Throwable $e) {if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    return revsheet_days($shifts,$bills,$vouchers,$unassignedBills,$unassignedVouchers);
}

function revsheet_day_state(PDO $pdo,string $store,string $date,string $status,?string $fingerprint=null,?string $error=null): void
{
    $now=(new DateTimeImmutable('now',new DateTimeZone('Asia/Ho_Chi_Minh')))->format('Y-m-d H:i:s');
    $sql='INSERT INTO revenue_sheet_days(store_id,business_date,status,fingerprint,error,attempted_at,synced_at) VALUES(?,?,?,?,?,?,?)';
    $sql.=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'
        ?' ON DUPLICATE KEY UPDATE status=VALUES(status),fingerprint=VALUES(fingerprint),error=VALUES(error),attempted_at=VALUES(attempted_at),synced_at=COALESCE(VALUES(synced_at),synced_at)'
        :' ON CONFLICT(store_id,business_date) DO UPDATE SET status=excluded.status,fingerprint=excluded.fingerprint,error=excluded.error,attempted_at=excluded.attempted_at,synced_at=COALESCE(excluded.synced_at,revenue_sheet_days.synced_at)';
    $pdo->prepare($sql)->execute([$store,$date,$status,$fingerprint,$error,$now,$status==='synced'?$now:null]);
}

function revsheet_state(PDO $pdo,string $store,string $month): array
{
    $q=$pdo->prepare('SELECT * FROM revenue_sheet_configs WHERE store_id=? AND month=?');$q->execute([$store,$month]);$row=$q->fetch();
    $config=$row ? json_decode($row['config_json'],true,512,JSON_THROW_ON_ERROR):null;
    $q=$pdo->prepare('SELECT * FROM revenue_sheet_days WHERE store_id=? AND business_date LIKE ?');$q->execute([$store,$month.'-%']);
    $states=array_column($q->fetchAll(),null,'business_date');
    $days=revsheet_load_days($pdo,$store,$month);
    $currentDates=array_column($days,'date');
    foreach ($states as $date=>$old) {
        if (!in_array($date,$currentDates,true) && $old['synced_at']!==null) {
            // A correction moved the last source away. Clear only dates we previously wrote.
            $days[]=['date'=>$date,'values'=>array_fill(0,5,0.0),'ready'=>true,'cleared'=>true,'unassignedBills'=>0,'unassignedVouchers'=>0];
        }
    }
    usort($days,fn($a,$b)=>strcmp($a['date'],$b['date']));
    foreach ($days as &$day) {
        $state=$states[$day['date']] ?? [];
        if (($day['shiftCount'] ?? 0)===0 && !empty($state['synced_at']) && !$day['ready']) {
            // Previously exported day whose counted cash moved away. Keep remaining orphan
            // transactions and reconcile against zero remaining counted cash, instead of stale totals.
            $day['ready']=true;
            $day['reconciledWithoutShift']=true;
        }
        $fingerprint=hash('sha256',json_encode([$config,$day['values']],JSON_THROW_ON_ERROR));
        $status=$state['status'] ?? 'pending';
        if ($status==='synced' && ($state['fingerprint'] ?? '')!==$fingerprint) $status='pending';
        $day+=['status'=>$day['ready']?$status:'waiting','error'=>$day['ready']?($state['error'] ?? null):null,'syncedAt'=>$state['synced_at'] ?? null,'fingerprint'=>$fingerprint];
    }
    unset($day);
    return ['config'=>$config,'enabled'=>$row ? (bool)$row['enabled']:true,'days'=>$days];
}

/** With $date, only that business day is written; other days keep their state. */
function revsheet_sync_month(PDO $pdo,string $store,string $month,?callable $send=null,bool $force=false,?string $date=null): array
{
    revsheet_lock($pdo);
    try {
        $state=revsheet_state($pdo,$store,$month);
        if (!$state['config'] || !$state['enabled']) return $state;
        $pending=array_values(array_filter($state['days'],fn($day)=>$day['ready'] && ($date===null || $day['date']===$date) && ($force || $day['status']!=='synced')));
        if (!$pending) return $state;
        $config=$state['config'];$request=$send ?? 'revsheet_google';
        try {
            $tab="'".str_replace("'","''",$config['tab'])."'";
            $response=$request($config,'/values/'.rawurlencode($tab.'!A1:G5000').'?valueRenderOption=UNFORMATTED_VALUE&dateTimeRenderOption=SERIAL_NUMBER','GET',null);
            $plan=revsheet_write_plan($config,$pending,$response['values'] ?? []);
            foreach ($plan['errors'] as $date=>$error) revsheet_day_state($pdo,$store,$date,'error',null,$error);
            revsheet_write($config,$plan['data'],$request);
            foreach ($pending as $day) if (in_array($day['date'],$plan['dates'],true)) revsheet_day_state($pdo,$store,$day['date'],'synced',$day['fingerprint']);
        } catch (Throwable $e) {
            foreach ($pending as $day) revsheet_day_state($pdo,$store,$day['date'],'error',null,substr($e->getMessage(),0,1000));
        }
        return revsheet_state($pdo,$store,$month);
    } finally {revsheet_unlock($pdo);}
}

/** Called only after the shift transaction commits. The cron worker handles network retries. */
function revsheet_queue_closed_shift(PDO $pdo,string $store,string $id): void
{
    try {
        revsheet_schema($pdo);
        $q=$pdo->prepare('SELECT COALESCE(c.business_date,SUBSTR(s.opened_at,1,10)) AS business_date FROM cashier_shifts s LEFT JOIN takeaway_shift_sessions t ON t.shift_id=s.id AND t.store_id=s.store_id LEFT JOIN takeaway_business_cycles c ON c.id=t.cycle_id AND c.store_id=s.store_id WHERE s.store_id=? AND s.id=?');
        $q->execute([$store,$id]);$date=$q->fetchColumn();
        if (!$date) return;
        $q=$pdo->prepare('SELECT 1 FROM revenue_sheet_configs WHERE store_id=? AND month=? AND enabled=1');$q->execute([$store,substr($date,0,7)]);
        if ($q->fetchColumn()) revsheet_day_state($pdo,$store,$date,'pending');
    } catch (Throwable $e) { error_log('Revenue Sheet queue: '.$e->getMessage()); }
}
