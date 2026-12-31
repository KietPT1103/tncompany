<?php
declare(strict_types=1);

/** Fixed layout of the monthly revenue template. Google transport is loaded only when needed. */
function revsheet_config(array $input): array
{
    $url=trim((string)($input['url'] ?? ''));
    $parts=parse_url($url);
    if (!$parts || ($parts['scheme'] ?? '')!=='https' || ($parts['host'] ?? '')!=='docs.google.com'
        || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])
        || !preg_match('~^/spreadsheets/d/([A-Za-z0-9_-]{1,160})(?:/|$)~',$parts['path'] ?? '',$match)) {
        throw new InvalidArgumentException('Nhập link Google Sheets hợp lệ (https://docs.google.com/spreadsheets/d/...).');
    }
    $month=trim((string)($input['month'] ?? ''));
    if (!preg_match('/^20\d{2}-(0[1-9]|1[0-2])$/D',$month)) throw new InvalidArgumentException('Tháng phải có dạng YYYY-MM.');
    $tab=trim((string)($input['tab'] ?? ''));
    if ($tab==='' || strlen($tab)>300 || preg_match('/[\x00-\x1F]/',$tab)) throw new InvalidArgumentException('Nhập tên tab trong Sheet.');
    return ['url'=>'https://docs.google.com/spreadsheets/d/'.$match[1].'/edit','spreadsheetId'=>$match[1],'tab'=>$tab,'month'=>$month];
}

function revsheet_date($value): ?string
{
    if (is_int($value) || is_float($value)) {
        if (!is_finite((float)$value) || $value<36526 || $value>73415 || floor($value)!=(float)$value) return null;
        return (new DateTimeImmutable('1899-12-30',new DateTimeZone('UTC')))->modify('+'.(int)$value.' days')->format('Y-m-d');
    }
    $text=trim((string)$value);
    foreach (['!d/m/Y'=>'d/m/Y','!Y-m-d'=>'Y-m-d'] as $format=>$check) {
        $date=DateTimeImmutable::createFromFormat($format,$text);
        if ($date && $date->format($check)===$text) return $date->format('Y-m-d');
    }
    return null;
}

/** Aggregate actual transactions, never a client preview. Closing counts include incoming transfers. */
function revsheet_days(array $shifts,array $bills,array $vouchers,array $unassignedBills=[],array $unassignedVouchers=[]): array
{
    $byShift=[];
    foreach ($shifts as $shift) $byShift[(string)$shift['id']]=['sales'=>0.0,'transfer'=>0.0,'income'=>0.0,'expense'=>0.0,'received'=>0.0];
    foreach ($bills as $bill) {
        $id=(string)($bill['shift_id'] ?? '');
        if (!isset($byShift[$id]) || $bill['status']==='cancelled') continue;
        $byShift[$id]['sales']+=(float)$bill['total'];
        if (($bill['payment_method'] ?? '')==='transfer') $byShift[$id]['transfer']+=(float)$bill['total'];
    }
    foreach ($vouchers as $voucher) {
        $id=(string)($voucher['shift_id'] ?? '');
        if (!isset($byShift[$id]) || !empty($voucher['cancelled_at']) || empty($voucher['include_in_cash_flow'])) continue;
        $key=$voucher['voucher_type']==='expense'?'expense':(!empty($voucher['source_shift_id'])?'received':'income');
        $byShift[$id][$key]+=(float)$voucher['amount'];
    }
    $days=[];
    $empty=fn($date,$ready)=>['date'=>$date,'values'=>array_fill(0,5,0.0),'ready'=>$ready,'final'=>false,'shiftCount'=>0,'unassignedBills'=>0,'unassignedVouchers'=>0];
    foreach ($shifts as $shift) {
        $date=$shift['business_date'] ?? substr($shift['opened_at'],0,10);
        if (!isset($days[$date])) $days[$date]=$empty($date,true);
        $day=&$days[$date];
        $day['shiftCount']++;
        $sum=$byShift[(string)$shift['id']];
        $closed=$shift['status']==='closed' && $shift['closing_cash']!==null;
        $bound=!empty($shift['cycle_id']);
        $day['ready']=$day['ready'] && $closed && (!$bound || !empty($shift['cycle_closed_at']));
        $day['final']=$day['final'] || ($closed && ($bound ? !empty($shift['cycle_closed_at']) : in_array($shift['shift_type'],['single','shift_3'],true)));
        $surplus=$closed ? (float)$shift['closing_cash']-(float)$shift['opening_cash']-($sum['sales']-$sum['transfer']+$sum['income']+$sum['received']-$sum['expense']) : 0.0;
        foreach ([$sum['sales'],$sum['transfer'],$sum['expense'],$sum['income'],$surplus] as $i=>$amount) $day['values'][$i]+=$amount;
        unset($day);
    }
    // Unassigned admin/legacy entries have no business-cycle binding: use transaction calendar date.
    // Reconcile their net cash against the same day's counted cash so revenue and surplus cannot double count it.
    foreach ($unassignedBills as $bill) {
        if ($bill['status']==='cancelled') continue;
        $date=$bill['transaction_date'];
        if (!isset($days[$date])) $days[$date]=$empty($date,false);
        $amount=(float)$bill['total'];$transfer=($bill['payment_method'] ?? '')==='transfer';
        $days[$date]['values'][0]+=$amount;
        if ($transfer) $days[$date]['values'][1]+=$amount;
        else $days[$date]['values'][4]-=$amount;
        $days[$date]['unassignedBills']++;
    }
    foreach ($unassignedVouchers as $voucher) {
        if (!empty($voucher['cancelled_at']) || empty($voucher['include_in_cash_flow']) || !empty($voucher['source_shift_id'])) continue;
        $date=$voucher['transaction_date'];
        if (!isset($days[$date])) $days[$date]=$empty($date,false);
        $amount=(float)$voucher['amount'];$expense=$voucher['voucher_type']==='expense';
        $days[$date]['values'][$expense?2:3]+=$amount;
        $days[$date]['values'][4]+=$expense?$amount:-$amount;
        $days[$date]['unassignedVouchers']++;
    }
    ksort($days);
    foreach ($days as &$day) { $day['ready']=$day['ready'] && $day['final'];unset($day['final']);$day['values']=array_map(fn($v)=>round($v,2),$day['values']); }
    unset($day);
    return array_values($days);
}

function revsheet_write_plan(array $config,array $days,array $rows): array
{
    $headers=array_map(fn($value)=>strtolower(trim(preg_replace('/\s+/u',' ',(string)$value))),array_slice($rows[0] ?? [],1,5));
    if ($headers!==['doanh thu máy','chuyển khoản','chi','thu','tiền dư']) {
        throw new InvalidArgumentException('Dòng 1, cột B–F phải là: Doanh thu máy, Chuyển khoản, Chi, Thu, Tiền dư. Chưa ghi dữ liệu.');
    }
    $index=[];
    foreach ($rows as $i=>$row) {
        $date=revsheet_date($row[0] ?? null);
        if ($date!==null && $i>0) $index[$date][]=$i+1;
    }
    $data=$errors=$dates=[];
    foreach ($days as $day) {
        if (!$day['ready'] || substr($day['date'],0,7)!==$config['month']) continue;
        $matches=$index[$day['date']] ?? [];
        if (count($matches)!==1) { $errors[$day['date']]=count($matches)>1?'Ngày bị trùng trong cột A.':'Không tìm thấy ngày trong cột A.';continue; }
        $row=$matches[0];
        $data[]=['range'=>"'".str_replace("'","''",$config['tab'])."'!B$row:F$row",'values'=>[$day['values']]];
        $dates[]=$day['date'];
    }
    return ['data'=>$data,'dates'=>$dates,'errors'=>$errors];
}

function revsheet_google(array $config,string $suffix,string $method='GET',?array $body=null): array
{
    require_once __DIR__.'/payroll_publication.php';
    require_once __DIR__.'/payroll_google.php';
    return paygoogle_request($config,$suffix,$method,$body);
}

function revsheet_write(array $config,array $data,?callable $send=null): void
{
    if ($data) ($send ?? 'revsheet_google')($config,'/values:batchUpdate','POST',['valueInputOption'=>'RAW','data'=>$data]);
}
