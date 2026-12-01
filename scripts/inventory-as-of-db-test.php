<?php
declare(strict_types=1);
require_once __DIR__.'/../public/api/_lib/inventory_stock_timeline.php';
class StockFixturePDO extends PDO {
    public function prepare(string $query,array $options=[]): PDOStatement|false {return parent::prepare(str_replace(' FOR UPDATE','',$query),$options);}
}
function check(bool $ok,string $message): void {if(!$ok)throw new RuntimeException($message);}
function rejects(callable $fn): void {try{$fn();}catch(RuntimeException $e){return;}throw new RuntimeException('Expected closed stock date rejection');}
$pdo=new StockFixturePDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$pdo->sqliteCreateFunction('NOW',fn()=>'2026-12-03 12:00:00');
function db(): PDO {return $GLOBALS['pdo'];}
function products_inventory_ensure_schema(): void {}
$source=file_get_contents(__DIR__.'/../public/api/_lib/products_inventory.php');
$start=strpos($source,'function products_inventory_apply_check(');
$end=strpos($source,'function products_inventory_normalize_sales_items(',$start);
eval(str_replace("require_once __DIR__.'/inventory_stock_timeline.php';",'',substr($source,$start,$end-$start)));
$pdo->exec('CREATE TABLE ingredients(id TEXT PRIMARY KEY,store_id TEXT,stock_quantity REAL,updated_at TEXT);
CREATE TABLE inventory_receipts(id TEXT PRIMARY KEY,store_id TEXT,receipt_date TEXT,status TEXT);
CREATE TABLE inventory_receipt_items(receipt_id TEXT,ingredient_id TEXT,quantity REAL);
CREATE TABLE inventory_stock_movements(receipt_id TEXT,ingredient_id TEXT,quantity REAL);
CREATE TABLE inventory_issues(id TEXT PRIMARY KEY,store_id TEXT,issue_date TEXT,status TEXT);
CREATE TABLE inventory_issue_items(issue_id TEXT,ingredient_id TEXT,base_quantity REAL,stock_before REAL,stock_after REAL,quantity REAL);
CREATE TABLE inventory_checks(id TEXT PRIMARY KEY,store_id TEXT,check_code TEXT,check_date TEXT,status TEXT,completed_at TEXT);
CREATE TABLE inventory_check_items(id INTEGER PRIMARY KEY AUTOINCREMENT,check_id TEXT,ingredient_id TEXT,system_quantity REAL,actual_quantity REAL,variance_quantity REAL,is_counted INTEGER);');
$pdo->exec("INSERT INTO ingredients VALUES('milk','cafe',10,NULL);
INSERT INTO inventory_receipts VALUES('r1','cafe','2026-12-01','completed'),('r2','other','2026-12-01','completed');
INSERT INTO inventory_receipt_items VALUES('r1','milk',1),('r2','milk',999);
INSERT INTO inventory_stock_movements VALUES('r1','milk',5),('r2','milk',999);
INSERT INTO inventory_issues VALUES('i1','cafe','2026-12-02','completed'),('i2','cafe','2026-12-02','cancelled'),('i3','cafe','2026-12-02','completed');
INSERT INTO inventory_issue_items VALUES('i1','milk',2,12,10,0.002),('i2','milk',999,1000,1,999),('i3','milk',999,NULL,NULL,999);");
$events=inventory_stock_events($pdo,'cafe');
check(inventory_timeline_quantity(10,$events['milk'],'2026-11-30')===7.0,'posted base movements, cancelled/unposted and other store excluded');
$pdo->exec("INSERT INTO inventory_checks VALUES('z-first','cafe','KK-1','2026-11-30','completed','2026-12-03 12:00:00');
INSERT INTO inventory_check_items(check_id,ingredient_id,system_quantity,actual_quantity,variance_quantity,is_counted) VALUES('z-first','milk',7,10,3,1);");
$pdo->beginTransaction(); products_inventory_apply_check('z-first'); $pdo->commit();
check((float)$pdo->query('SELECT stock_quantity FROM ingredients')->fetchColumn()===13.0,'real apply_check retains later net +3');
$events=inventory_stock_events($pdo,'cafe');
check(inventory_timeline_quantity(13,$events['milk'],'2026-11-30')===10.0,'dated report matches approved count');
check(inventory_timeline_quantity(13,$events['milk'],'2026-12-02')===13.0,'dated report includes later net movements');
$pdo->exec("INSERT INTO inventory_checks VALUES('a-second','cafe','KK-2','2026-11-30','completed','2026-12-03 12:00:00');
INSERT INTO inventory_check_items(check_id,ingredient_id,system_quantity,actual_quantity,variance_quantity,is_counted) VALUES('a-second','milk',10,9,-1,1);");
$pdo->beginTransaction(); products_inventory_apply_check('a-second'); $pdo->commit();
$events=inventory_stock_events($pdo,'cafe');
check((float)$pdo->query('SELECT stock_quantity FROM ingredients')->fetchColumn()===12.0,'same-second new approval updates current');
check(inventory_timeline_quantity(12,$events['milk'],'2026-11-30')===9.0,'same-second replay follows item sequence rather than UUID');
$pdo->exec("INSERT INTO inventory_checks VALUES('newer','cafe','KK-3','2026-12-02','completed','2026-12-03 12:00:00');
INSERT INTO inventory_check_items(check_id,ingredient_id,system_quantity,actual_quantity,variance_quantity,is_counted) VALUES('newer','milk',12,8,-4,1);");
$pdo->beginTransaction(); products_inventory_apply_check('newer'); $pdo->commit();
$pdo->exec("INSERT INTO inventory_checks VALUES('older','cafe','KK-4','2026-11-29','completed','2026-12-03 12:00:00');
INSERT INTO inventory_check_items(check_id,ingredient_id,system_quantity,actual_quantity,variance_quantity,is_counted) VALUES('older','milk',7,6,-1,1);");
$pdo->beginTransaction(); products_inventory_apply_check('older'); $pdo->commit();
check((float)$pdo->query('SELECT stock_quantity FROM ingredients')->fetchColumn()===8.0,'late older checkpoint preserves newer current count');
rejects(fn()=>inventory_stock_require_open_date($pdo,'cafe','milk','2026-12-01'));
inventory_stock_require_open_date($pdo,'cafe','milk','2026-12-03');
inventory_stock_require_open_date($pdo,'other','milk','2026-12-01');
$pdo->exec('DROP TABLE inventory_stock_movements');
$events=inventory_stock_events($pdo,'cafe');
check(count($events['milk'])>0,'legacy database without movement table supported');
echo "PASS stock timeline database integration: base units, scopes, delayed approval, same-second counts, newer checkpoints and closed-date protection\n";
