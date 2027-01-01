<?php
$authSource = file_get_contents(__DIR__ . '/../public/api/_lib/auth.php');
eval(str_replace('<?php', '', str_replace('auth_ensure_tables();', '', str_replace('__DIR__', var_export(realpath(__DIR__ . '/../public/api/_lib'), true), $authSource))));
require __DIR__ . '/../public/api/_lib/revenue_hub.php';
function check($value, $message) { if (!$value) throw new RuntimeException($message); }
check(auth_has_permission(['role'=>'admin','permissions'=>[]], 'revenue_hub.view'), 'Admin automatically has hub access');
check(auth_has_permission(['role'=>'admin','permissions'=>['revenue_hub.view']], 'revenue_hub.view'), 'Explicit admin grant');
check(in_array('revenue_hub.view', auth_default_permissions_for_role('admin')), 'Admin default grants hub');
check(in_array('revenue_hub.view', auth_effective_permissions(['role'=>'admin','permissions_json'=>null])), 'Existing admin automatically has hub');
check(!auth_has_permission(['role'=>'user','permissions'=>[]], 'revenue_hub.view'), 'Other roles still denied without grant');
check(auth_has_permission(['role'=>'user','permissions'=>['revenue_hub.view']], 'revenue_hub.view'), 'Other roles can receive grant');
foreach ([['2026-02-30','2026-03-01'],['2026-10-02','2026-10-01'],['2026-01-01','2026-04-04']] as [$a,$b]) {
    try { revenue_dates($a,$b); throw new RuntimeException('Accepted invalid range'); } catch (InvalidArgumentException $e) {}
}
$p = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$p->exec("CREATE TABLE stores(id TEXT,name TEXT); INSERT INTO stores VALUES('cafe','Nước'),('bakery','Bánh');
CREATE TABLE cashier_shifts(id TEXT,store_id TEXT,shift_type TEXT,opened_at TEXT);
INSERT INTO cashier_shifts VALUES('s1','cafe','shift_1','2026-10-25 06:00:00');
CREATE TABLE bills(id TEXT,store_id TEXT,shift_id TEXT,total REAL,status TEXT,payment_method TEXT,created_at TEXT);
INSERT INTO bills VALUES('a','cafe','s1',100,'completed','cash','2026-10-25 07:00:00'),('b','cafe',NULL,200,'completed','transfer','2026-10-25 08:00:00'),('c','cafe','s1',999,'cancelled','cash','2026-10-25 09:00:00');
CREATE TABLE categories(id TEXT,name TEXT,counts_as_cup INTEGER);
INSERT INTO categories VALUES('drink','Cà phê',1),('cake','Bánh',0);
CREATE TABLE products(store_id TEXT,product_code TEXT,category_id TEXT);
INSERT INTO products VALUES('cafe','coffee','drink'),('cafe','cake','cake');
CREATE TABLE bill_items(bill_id TEXT,menu_id TEXT,quantity REAL,counts_as_cup INTEGER);
INSERT INTO bill_items VALUES('a','coffee',2,NULL),('a','cake',3,1),('b','coffee',1,0),('c','coffee',99,1);
CREATE TABLE cash_vouchers(store_id TEXT,shift_id TEXT,voucher_type TEXT,amount REAL,include_in_cash_flow INTEGER,cancelled_at TEXT,happened_at TEXT);
INSERT INTO cash_vouchers VALUES('cafe','s1','expense',20,1,NULL,'2026-10-25 10:00:00'),('cafe','s1','expense',99,0,NULL,'2026-10-25 10:00:00'),('cafe','s1','expense',88,1,'cancelled','2026-10-25 10:00:00');");
require_once __DIR__ . '/../public/api/_lib/stores.php';
stores_ensure_schema($p);
$p->exec("UPDATE stores SET show_in_revenue=1 WHERE id='cafe'");
$r = revenue_tn($p,'2026-10-25','2026-10-25','cafe');
check($r['totals']['revenue'] === 300.0, 'Revenue excludes cancelled');
check($r['totals']['cash'] === 100.0 && $r['totals']['transfer'] === 200.0, 'Payments');
check($r['totals']['cups'] === 5.0 && $r['totals']['bakery'] === 3.0, 'Historical cup snapshot is honored independently of bakery, explicit false honored');
check($r['totals']['expense'] === 20.0, 'Only counted expenses');
check($r['days'][0]['shifts']['unassigned']['revenue'] === 200.0, 'Unassigned preserved');
for ($i=0;$i<2100;$i++) $p->exec("INSERT INTO bills VALUES('bulk$i','cafe','s1',1,'completed','cash','2026-10-25 12:00:00')");
check(revenue_tn($p,'2026-10-25','2026-10-25','cafe')['totals']['revenue'] === 2400.0, 'No 2000 bill cap');
check(revenue_tn($p,'2026-10-26','2026-10-26','cafe')['totals']['revenue'] === 0.0, 'Empty day');
$p->exec("CREATE TABLE takeaway_shift_sessions(shift_id TEXT,shift_number INTEGER); INSERT INTO takeaway_shift_sessions VALUES('s1',10)");
$dynamic=revenue_tn($p,'2026-10-25','2026-10-25','cafe');
check(($dynamic['days'][0]['shifts']['shift_10']['revenue'] ?? 0)===2200.0,'Configured Ca 10 remains visible in transaction-date reporting');
check($dynamic['days'][0]['shifts']['shift_10']['expense']===20.0,'Configured voucher uses the same dynamic slot');
echo "TN revenue: PASS\n";

$p->exec("INSERT INTO bills VALUES('hidden','bakery',NULL,9999,'completed','cash','2026-10-25 07:00:00')");
$p->exec("INSERT INTO cash_vouchers VALUES('bakery',NULL,'expense',999,1,NULL,'2026-10-25 10:00:00')");
$visible=revenue_tn($p,'2026-10-25','2026-10-25','all');
check(array_column($visible['stores'],'id')===['cafe'],'Only selected stores appear');
check($visible['totals']['revenue']===2400.0 && $visible['totals']['expense']===20.0,'Hidden bills and vouchers excluded from all stores');
try { revenue_tn($p,'2026-10-25','2026-10-25','bakery'); throw new RuntimeException('Hidden store accepted'); } catch (InvalidArgumentException $e) {}
$p->exec('UPDATE stores SET show_in_revenue=0');
$empty=revenue_tn($p,'2026-10-25','2026-10-25','all');
check($empty['stores']===[] && $empty['totals']['revenue']===0.0 && $empty['totals']['expense']===0.0,'No selected stores returns zero totals');
echo "PASS revenue store visibility\n";

$p->exec("ALTER TABLE bill_items ADD COLUMN name TEXT;
INSERT INTO stores(id,name,show_in_revenue) VALUES('farm','Farm',1);
INSERT INTO categories VALUES('tickets','Vé farm',0);
INSERT INTO products VALUES('farm','adult','tickets'),('farm','free','tickets'),('farm','drink','drink');
INSERT INTO bills VALUES('farm-sale','farm',NULL,240000,'completed','cash','2026-10-25 08:00:00'),
('farm-cancel','farm',NULL,120000,'cancelled','cash','2026-10-25 09:00:00');
INSERT INTO bill_items VALUES('farm-sale','adult',2,0,'Vé người lớn'),('farm-sale','free',3,0,'Vé miễn phí'),
('farm-sale','drink',1,1,'Nước'),('farm-cancel','adult',1,0,'Vé người lớn');");
$farm = revenue_tn($p,'2026-10-25','2026-10-25','farm');
$ticketCounts = array_column($farm['tickets'], 'quantity', 'code');
check($ticketCounts === ['free'=>3.0,'adult'=>2.0] || $ticketCounts === ['adult'=>2.0,'free'=>3.0], 'Tickets include free admissions and exclude cancelled bills and drinks');
check(count(revenue_tn($p,'2026-10-25','2026-10-25','all')['tickets']) === 2, 'All stores includes Farm tickets');
check(revenue_tn($p,'2026-10-26','2026-10-26','farm')['tickets'] === [], 'No tickets outside selected dates');
echo "PASS Farm ticket quantities\n";

$p->exec("INSERT INTO bill_items VALUES('farm-sale','legacy-ticket',4,0,'Vé Farm Trên 1m2'),
('farm-sale','legacy-horse',2,0,'Cưỡi ngựa 30 phút + chụp ảnh');");
$historical = array_column(revenue_tn($p,'2026-10-25','2026-10-25','farm')['tickets'], 'quantity', 'code');
check(($historical['legacy-ticket'] ?? 0) === 4.0, 'Ticket snapshot survives missing product/category link');
check(($historical['legacy-horse'] ?? 0) === 2.0, 'Horse riding ticket snapshots are included');
check(!isset($historical['drink']), 'Unrelated Farm drinks remain excluded');
echo "PASS historical Farm tickets\n";

// Midnight in Vietnam falls at 17:00 UTC on the preceding calendar date.
$p->exec("UPDATE stores SET show_in_revenue=1 WHERE id='cafe'");
$p->exec("INSERT INTO bills(id,store_id,total,status,payment_method,created_at) VALUES
 ('prior','cafe',1000,'completed','cash','2026-12-31 16:59:59'),
 ('first','cafe',10,'completed','cash','2026-12-31 17:00:00'),
 ('last','cafe',20,'completed','transfer','2027-01-01 16:59:59'),
 ('after','cafe',2000,'completed','cash','2027-01-01 17:00:00');
 INSERT INTO cash_vouchers(store_id,voucher_type,amount,include_in_cash_flow,happened_at)
 VALUES ('cafe','income',5,1,'2027-01-01 23:59:59')");
$jan = revenue_tn($p,'2027-01-01','2027-01-01','cafe');
check($jan['totals']['revenue']===30.0 && $jan['totals']['income']===5.0,'UTC sales and local vouchers must match the same Vietnam day');
