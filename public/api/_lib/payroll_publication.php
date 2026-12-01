<?php
declare(strict_types=1);

function paypub_hourly(array $entry): bool {
    return ($entry['salary_type'] ?? '') === 'hourly';
}
/** Match admin's employee-profile hydration before calculating/publication. */
function paypub_hydrate(array $entry,array $profile): array {
    $type=$profile['salary_type'] ?? 'hourly';
    if(in_array($type,['monthly','fixed'],true)) { $entry['salary_type']='monthly'; return $entry; }
    $allowances=json_decode($profile['allowances_json'] ?? '[]',true) ?: [];
    if($allowances && !(json_decode($entry['allowances_json'] ?? '[]',true) ?: [])) {
        $entry['allowances_json']=$profile['allowances_json'];
        $entry['salary_type']=$type;
        foreach(['expected_work_days','attendance_bonus_enabled','attendance_bonus_days','attendance_bonus_amount'] as $key) $entry[$key]=$profile[$key] ?? 0;
    }
    return $entry;
}
function paypub_col(string $column): int {
    if (!preg_match('/^[A-Z]{1,2}$/D', $column)) throw new InvalidArgumentException('Cột phải từ A đến ZZ.');
    $index=0; foreach(str_split($column) as $letter) $index=$index*26+ord($letter)-64;
    return $index-1;
}
function paypub_config(array $input): array {
    $url=trim((string)($input['url'] ?? ''));
    if (!preg_match('~^https://docs\.google\.com/spreadsheets/d/([a-zA-Z0-9_-]+)(?:/|$)~D',$url,$match)) throw new InvalidArgumentException('Nhập link Google Sheet hợp lệ.');
    $tab=trim((string)($input['tab'] ?? '')); $prefix=trim((string)($input['prefix'] ?? ''));
    if ($tab==='' || strlen($tab)>200 || !preg_match('/^[A-Za-z0-9_-]{1,40}$/D',$prefix)) throw new InvalidArgumentException('Nhập tên tab và tiền tố mã quầy.');
    $columns=[]; foreach(['code','hours','weekend','total','net','name','role'] as $key) {
        $columns[$key]=strtoupper(trim((string)($input['columns'][$key] ?? ''))); paypub_col($columns[$key]);
    }
    if(trim((string)($input['columns']['receipt'] ?? ''))!=='') {
        $columns['receipt']=strtoupper(trim((string)$input['columns']['receipt'])); paypub_col($columns['receipt']);
    }
    if(count(array_unique($columns))!==count($columns)) throw new InvalidArgumentException('Các cột cấu hình không được trùng nhau.');
    return ['url'=>$url,'spreadsheetId'=>$match[1],'tab'=>$tab,'prefix'=>$prefix,'columns'=>$columns];
}
function paypub_plan(array $entries,array $rows,array $config): array {
    $index=[]; $column=paypub_col($config['columns']['code']);
    foreach($rows as $i=>$row) { $key=trim((string)($row[$column] ?? '')); if($key!=='') $index[$key][]=$i+1; }
    $codes=[]; foreach($entries as $entry) if(paypub_hourly($entry)) { $code=trim((string)$entry['employee_code']); $codes[$code]=($codes[$code] ?? 0)+1; }
    $items=[];
    foreach($entries as $entry) {
        if(!paypub_hourly($entry)) continue;
        $code=trim((string)$entry['employee_code']); $key=$config['prefix'].'-'.$code; $found=$index[$key] ?? [];
        $status=$code===''?'error':(($codes[$code]>1 || count($found)>1)?'duplicate':(count($found)===1?'ready':'missing'));
        $items[]=['key'=>$key,'code'=>$code,'name'=>$entry['employee_name'],'hours'=>(float)$entry['total_hours'],'weekend'=>(float)$entry['weekend_hours'],'webTotal'=>(float)$entry['salary'],'role'=>$entry['role'] ?? '', 'row'=>$found[0] ?? null,'status'=>$status];
    }
    return $items;
}
function paypub_receipts(array $entries,array $rows,array $config): array {
    if(empty($config['columns']['receipt'])) throw new InvalidArgumentException('Hãy lưu cấu hình cột Ký nhận trong phần Đồng bộ Sheet trước.');
    $column=paypub_col($config['columns']['receipt']);
    $plan=paypub_plan($entries,$rows,$config); $items=[]; $index=0;
    foreach($entries as $entry) {
        if(!paypub_hourly($entry)) continue;
        $item=$plan[$index++];
        $value=trim((string)($rows[($item['row'] ?? 0)-1][$column] ?? ''));
        $editable=$item['status']==='ready' && $item['row']>=2 && ($value==='' || strtolower($value)==='x');
        $items[]=['entryId'=>$entry['id'],'checked'=>strtolower($value)==='x','editable'=>$editable,'row'=>$item['row'],
            'message'=>$editable?'':($item['status']==='missing'?'Chưa có nhân viên trên Sheet.':($item['status']==='duplicate'?'Mã nhân viên bị trùng.':'Ô ký nhận có nội dung khác hoặc mã không hợp lệ.'))];
    }
    return $items;
}
function paypub_compare(array $plan,array $rows,array $config): array {
    foreach($plan as &$item) {
        if($item['status']!=='ready') continue;
        $row=$rows[$item['row']-1] ?? [];
        $total=$row[paypub_col($config['columns']['total'])] ?? null;
        $net=$row[paypub_col($config['columns']['net'])] ?? null;
        $hours=$row[paypub_col($config['columns']['hours'])] ?? null;
        $weekend=$row[paypub_col($config['columns']['weekend'])] ?? null;
        if(!is_numeric($total) || !is_numeric($net) || !is_numeric($hours) || !is_numeric($weekend) || (float)$net>(float)$total || (float)$net<0) { $item['status']='error'; continue; }
        $item['sheetTotal']=(float)$total; $item['net']=(float)$net; $item['advance']=(float)$total-(float)$net;
        $item['difference']=(float)$total-$item['webTotal'];
        $item['status']=abs((float)$hours-$item['hours'])>0.001 || abs((float)$weekend-$item['weekend'])>0.001?'hours_changed':(abs($item['difference'])<0.01?'matched':'different');
    } unset($item); return $plan;
}
function paypub_schema(): void {
    db()->exec('CREATE TABLE IF NOT EXISTS payroll_publications (
        payroll_id VARCHAR(36) PRIMARY KEY, config_json LONGTEXT NULL, reconciliation_json LONGTEXT NULL,
        fingerprint CHAR(64) NULL, snapshot_json LONGTEXT NULL, published_at DATETIME NULL,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
}
function paypub_json($value): string { return json_encode($value,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR); }
function paypub_fingerprint(array $entries,array $config): string { return hash('sha256',paypub_json([$entries,$config])); }
function paypub_attendance_bonus(array $entry): float {
    if(empty($entry['attendance_bonus_enabled'])) return 0;
    $amount=max(0,(float)($entry['attendance_bonus_amount'] ?? 0));
    $days=max(0,(float)($entry['attendance_bonus_days'] ?? 0));
    if(!$days) return (float)round($amount);
    $dates=[];
    foreach(json_decode($entry['shifts_json'] ?? '[]',true) ?: [] as $shift) if(!empty($shift['isValid']) && !empty($shift['inTime']) && !empty($shift['outTime'])) {
        $value=$shift['date'] ?: $shift['inTime']; $stamp=strtotime($value);
        if($stamp!==false) $dates[date('Y-m-d',$stamp)]=true;
    }
    $absent=max(0,(float)($entry['expected_work_days'] ?? 0)-count($dates));
    return (float)round($amount*max(0,$days-$absent)/$days);
}
function paypub_salary(array $entry): float {
    $rate=max(0,(float)($entry['hourly_rate'] ?? 0));
    $base=(float)$entry['total_hours']*$rate;
    foreach(json_decode($entry['shifts_json'] ?? '[]',true) ?: [] as $shift) if(!empty($shift['isValid']) && (float)($shift['hourlyRateOverride'] ?? 0)>0) $base+=max(0,(float)$shift['hours'])*((float)$shift['hourlyRateOverride']-$rate);
    $multiplier=max(0,(float)($entry['hourly_multiplier'] ?? 1));
    $allowances=array_sum(array_column(json_decode($entry['allowances_json'] ?? '[]',true) ?: [],'amount'));
    $deductions=array_sum(array_map(fn($d)=>max(0,(float)($d['amount'] ?? 0)),json_decode($entry['deductions_json'] ?? '[]',true) ?: []));
    return (float)(ceil(max(0,($base+(float)$entry['weekend_hours']*1000)*$multiplier+$allowances+paypub_attendance_bonus($entry)-$deductions)/1000)*1000);
}
function paypub_entry(array $entry,?array $comparison=null): array {
    $multiplier=(float)($entry['hourly_multiplier'] ?? 1);
    $shifts=json_decode($entry['shifts_json'] ?? '[]',true) ?: [];
    $base=(float)$entry['total_hours']*(float)$entry['hourly_rate'];
    foreach($shifts as $shift) if(!empty($shift['isValid']) && (float)($shift['hourlyRateOverride'] ?? 0)>0) $base+=(float)$shift['hours']*((float)$shift['hourlyRateOverride']-(float)$entry['hourly_rate']);
    return ['code'=>(string)$entry['employee_code'],'name'=>$entry['employee_name'],'role'=>$entry['role'],
        'hours'=>(float)$entry['total_hours'],'hourlyRate'=>(float)$entry['hourly_rate'],'multiplier'=>$multiplier,'basePay'=>$base*$multiplier,
        'weekendHours'=>(float)$entry['weekend_hours'],'weekendRate'=>1000*$multiplier,'weekendBonus'=>(float)$entry['weekend_hours']*1000*$multiplier,
        'allowances'=>json_decode($entry['allowances_json'] ?? '[]',true) ?: [],'deductions'=>json_decode($entry['deductions_json'] ?? '[]',true) ?: [],
        'attendanceBonus'=>paypub_attendance_bonus($entry),'total'=>(float)$entry['salary'],'advance'=>$comparison['advance'] ?? null,'net'=>$comparison['net'] ?? null,'note'=>$entry['note'] ?? '',
        'shifts'=>array_values(array_map(fn($s)=>array_intersect_key($s,array_flip(['date','inTime','outTime','hours','hourlyRateOverride','isWeekend','isValid'])), $shifts))];
}
