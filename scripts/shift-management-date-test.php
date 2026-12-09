<?php
declare(strict_types=1);
require_once __DIR__.'/../public/api/_lib/shift_management.php';
date_default_timezone_set('Asia/Ho_Chi_Minh');
$pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$pdo->exec("CREATE TABLE cashier_shifts(id TEXT,store_id TEXT,opened_at TEXT,closed_at TEXT,status TEXT);
INSERT INTO cashier_shifts VALUES
('previous','cart','2026-12-07 17:56:25','2026-12-08 02:42:16','closed'),
('overnight','cart','2026-12-08 18:56:12','2026-12-09 02:07:35','closed'),
('start','cart','2026-12-08 00:00:00',NULL,'open'),
('end','cart','2026-12-08 23:59:59',NULL,'open'),
('future','cart','2026-12-09 00:00:00',NULL,'open'),
('old-open','cart','2026-12-06 06:00:00',NULL,'open'),
('other','other','2026-12-08 12:00:00',NULL,'open');");
function db():PDO { global $pdo; return $pdo; }
function pos_shift_payload(array $row):array { return $row; }
class DateResponse extends RuntimeException { public function __construct(public array $data) {} }
function respond_ok(array $data):never { throw new DateResponse($data); }
$source=file_get_contents(__DIR__.'/../public/api/_lib/shift_management_routes.php');
$start=strpos($source,"    if (\$resource === 'shift-management'");
$end=strpos($source,"    if (\$resource === 'shift-review'",$start);
$handler=substr($source,$start,$end-$start);
$resource='shift-management';$method='GET';$posStoreId='cart';$_GET=['date'=>'2026-12-08'];
try { eval($handler); } catch (DateResponse $response) {
    $ids=array_column($response->data['items'],'id');
    if ($ids!==['end','overnight','start']) throw new RuntimeException('Expected only shifts opened on selected day; got '.json_encode($ids));
    echo "PASS management lists shifts by opening date, midnight boundaries and store scope\n";
    exit(0);
}
throw new RuntimeException('Missing response');
