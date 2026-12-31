<?php
declare(strict_types=1);
require_once __DIR__.'/_lib/bootstrap.php';
require_once __DIR__.'/_lib/auth.php';
require_once __DIR__.'/_lib/stores.php';
require_once __DIR__.'/_lib/revenue_sheet_sync.php';
$user=auth_require(['admin']);
$method=$_SERVER['REQUEST_METHOD'] ?? 'GET';
try {
    if (!in_array($method,['GET','POST'],true)) respond_error('Method not allowed',405);
    $body=$method==='POST'?read_json_body():[];
    $store=trim((string)($_GET['storeId'] ?? ''));
    $month=trim((string)($_GET['month'] ?? ''));
    if (!preg_match('/^20\d{2}-(0[1-9]|1[0-2])$/D',$month)) respond_error('Tháng không hợp lệ.',422);
    $record=stores_find(db(),$store);
    if (!$record) respond_error('Không tìm thấy quầy.',404);
    revsheet_schema(db());
    if ($method==='POST') {
        if (($body['action'] ?? '')==='save') {
            if (!is_array($body['config'] ?? null)) throw new InvalidArgumentException('Cấu hình Sheet không hợp lệ.');
            $config=revsheet_config(array_merge($body['config'] ?? [],['month'=>$month]));
            $enabled=($body['enabled'] ?? true)===true;
            $existing=revsheet_state(db(),$store,$month)['config'];
            $sameDestination=$existing && $existing['spreadsheetId']===$config['spreadsheetId'] && $existing['tab']===$config['tab'];
            // Disabling a saved destination must work even during Google/credential outages.
            if ($enabled || !$sameDestination) {
                $metadata=revsheet_google($config,'?fields=sheets.properties.title');
                $titles=array_map(fn($sheet)=>$sheet['properties']['title'],$metadata['sheets'] ?? []);
                if (!in_array($config['tab'],$titles,true)) throw new InvalidArgumentException('Không tìm thấy tên tab này. Kiểm tra chính tả và quyền chỉnh sửa Sheet.');
            }
            revsheet_save(db(),$store,$config,$enabled);
        } elseif (($body['action'] ?? '')==='sync') {
            $state=revsheet_state(db(),$store,$month);
            if (!$state['config']) throw new InvalidArgumentException('Hãy lưu link Sheet trước.');
            if (!$state['enabled']) throw new InvalidArgumentException('Hãy bật và lưu đồng bộ trước.');
            respond_ok(revsheet_sync_month(db(),$store,$month,null,true));
        } elseif (($body['action'] ?? '')==='syncDay') {
            $date=trim((string)($body['date'] ?? ''));
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date) || substr($date,0,7)!==$month) throw new InvalidArgumentException('Ngày không thuộc tháng đang chọn.');
            $state=revsheet_state(db(),$store,$month);
            if (!$state['config']) throw new InvalidArgumentException('Hãy lưu link Sheet trước.');
            if (!$state['enabled']) throw new InvalidArgumentException('Hãy bật và lưu đồng bộ trước.');
            $day=array_column($state['days'],null,'date')[$date] ?? null;
            if (!$day || !$day['ready']) throw new InvalidArgumentException('Ngày này chưa chốt ca cuối, chưa thể đồng bộ.');
            respond_ok(revsheet_sync_month(db(),$store,$month,null,true,$date));
        } else respond_error('Thao tác không hợp lệ.',422);
    }
    $state=revsheet_state(db(),$store,$month);
    $email=null;
    try {require_once __DIR__.'/_lib/payroll_google.php';$email=paygoogle_credentials()['client_email'];}catch(RuntimeException $e){}
    respond_ok($state+['serviceEmail'=>$email]);
} catch (InvalidArgumentException $e) {respond_error($e->getMessage(),422);}
catch (RuntimeException $e) {respond_error($e->getMessage(),503);}
