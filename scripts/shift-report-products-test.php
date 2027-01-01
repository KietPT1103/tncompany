<?php
declare(strict_types=1);
require_once __DIR__.'/../public/api/_lib/stores.php';
function check(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
$p = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$p->exec("CREATE TABLE stores(id TEXT PRIMARY KEY,name TEXT,created_at TEXT,updated_at TEXT);
INSERT INTO stores VALUES('farm','Farm',NULL,NULL),('cafe','Cafe',NULL,NULL);
CREATE TABLE products(store_id TEXT,product_code TEXT,product_name TEXT);
INSERT INTO products VALUES('farm','adult','Vé người lớn'),('farm','free','Vé miễn phí'),('farm','horse','Vé ngựa 30p'),('cafe','coffee','Coffee');
CREATE TABLE bills(id TEXT,store_id TEXT,status TEXT,created_at TEXT);
CREATE TABLE bill_items(bill_id TEXT,menu_id TEXT,quantity REAL);
-- Bills use UTC. Test midnight, the exact close and one second on either side.
INSERT INTO bills VALUES('morning','farm','completed','2026-12-04 17:00:00'),('afternoon','farm','completed','2026-12-05 11:00:00'),
('void','farm','cancelled','2026-12-05 10:00:00'),('old','farm','completed','2026-12-04 16:59:59'),
('later','farm','completed','2026-12-05 11:00:01'),('other','cafe','completed','2026-12-05 09:00:00');
INSERT INTO bill_items VALUES('morning','adult',2),('morning','free',3),('afternoon','ADULT',4),('void','adult',100),('old','adult',100),('later','adult',100),('other','adult',100);");
$config = stores_save($p,['role'=>'admin'],'farm',['shiftReportProducts'=>[['code'=>'adult','name'=>'ignored'],['code'=>'free'],['code'=>'horse']]]);
check(count($config['shiftReportProducts'] ?? []) === 3, 'Selected products must persist');
check($config['shiftReportProducts'][0]['name'] === 'Vé người lớn', 'Names come from store catalog');
try { stores_save($p,['role'=>'admin'],'farm',['shiftReportProducts'=>[['code'=>'coffee']]]); throw new RuntimeException('Foreign product accepted'); }
catch (DomainException $e) { check($e->getCode()===422,'Invalid product status'); }
require_once __DIR__.'/../public/api/_lib/shift_report_products.php';
$report = shift_report_products($p,'farm','2026-12-05','2026-12-05 18:00:00');
shift_report_products_schema($p);
check(array_column($report['items'],'quantity') === [6.0,3.0,0.0], 'Whole day, free and zero tickets; exclude cancelled, other days/stores and future sales');
check(shift_report_products($p,'cafe','2026-12-05','2026-12-05 18:00:00')['items']===[], 'Unconfigured stores have no section');
shift_report_products_save($p,'farm','shift-1',$report);
stores_save($p,['role'=>'admin'],'farm',['shiftReportProducts'=>[]]);
$p->exec("UPDATE bill_items SET quantity=999");
check(shift_report_products_saved($p,'farm','shift-1') === $report, 'Reprint snapshot survives settings and bill changes');
check(shift_report_products_saved($p,'cafe','shift-1') === null, 'Snapshots cannot cross stores');
echo "PASS configured daily products and frozen reprints\n";
