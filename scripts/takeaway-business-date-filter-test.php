<?php
declare(strict_types=1);
require_once __DIR__.'/../public/api/_lib/takeaway_shifts.php';
$pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
takeaway_shifts_schema($pdo);
$pdo->exec("CREATE TABLE bills(id TEXT,store_id TEXT,shift_id TEXT,created_at TEXT,total INTEGER);
INSERT INTO takeaway_business_cycles VALUES('old','cart','2026-12-04','2026-12-04 08:00:00',NULL),('new','cart','2026-12-05','2026-12-05 08:00:00',NULL);
INSERT INTO takeaway_shift_sessions VALUES('s3','old','cart',3,1,3,NULL),('s1','new','cart',1,0,3,NULL);
INSERT INTO bills VALUES('overnight','cart','s3','2026-12-05 00:21:43',30000),('today','cart','s1','2026-12-05 08:32:27',35000),('legacy','cart',NULL,'2026-12-03 17:00:00',10000),('foreign','other','s3','2026-12-05 12:00:00',90000);");
$date=takeaway_business_date_sql('bills','created_at',$pdo);
foreach(['2026-12-04'=>['legacy','overnight'],'2026-12-05'=>['today']] as $day=>$expected) {
    $query=$pdo->prepare("SELECT id FROM bills WHERE store_id=? AND $date>=? AND $date<=? ORDER BY id");
    $query->execute(['cart',$day,$day]);
    if($query->fetchAll(PDO::FETCH_COLUMN)!==$expected)throw new RuntimeException('Incorrect business day '.$day);
}
$query=$pdo->query("SELECT $date FROM bills WHERE id='foreign'");
if($query->fetchColumn()!=='2026-12-05')throw new RuntimeException('Cycle must belong to the same store');
// The same expression must work for voucher timestamps and aliases.
$pdo->exec('CREATE TABLE cash_vouchers AS SELECT id,store_id,shift_id,created_at AS happened_at FROM bills');
$date=takeaway_business_date_sql('voucher','happened_at',$pdo);
$query=$pdo->query("SELECT $date FROM cash_vouchers voucher WHERE id='overnight'");
if($query->fetchColumn()!=='2026-12-04')throw new RuntimeException('Voucher belongs to previous business day');
echo "PASS business-date filtering: overnight bills, vouchers, legacy rows and store isolation\n";
