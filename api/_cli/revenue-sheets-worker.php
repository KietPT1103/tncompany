<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/../_lib/bootstrap.php';
require_once __DIR__.'/../_lib/revenue_sheet_sync.php';
try {
    revsheet_schema(db());
    $configs=db()->query('SELECT store_id,month FROM revenue_sheet_configs WHERE enabled=1 ORDER BY month,store_id')->fetchAll();
    $failed=false;
    foreach ($configs as $config) {
        try {
            $state=revsheet_sync_month(db(),$config['store_id'],$config['month']);
            $errors=array_values(array_filter($state['days'],fn($day)=>$day['status']==='error'));
            $failed=$failed || count($errors)>0;
            echo json_encode(['storeId'=>$config['store_id'],'month'=>$config['month'],'synced'=>count(array_filter($state['days'],fn($day)=>$day['status']==='synced')),'errors'=>$errors],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR).PHP_EOL;
        } catch (Throwable $e) {$failed=true;fwrite(STDERR,$config['store_id'].' '.$config['month'].': '.$e->getMessage().PHP_EOL);}
    }
    exit($failed?1:0);
} catch (Throwable $e) {fwrite(STDERR,$e->getMessage().PHP_EOL);exit(1);}
