<?php
declare(strict_types=1);
require_once __DIR__.'/../public/api/_lib/inventory_stock_timeline.php';
function check($v,$m){if(!$v)throw new RuntimeException($m);}
$events=[['date'=>'2026-11-30','kind'=>'count','before'=>12,'actual'=>10,'order'=>'1'],['date'=>'2026-12-01','kind'=>'delta','delta'=>-2,'order'=>'0']];
check(inventory_timeline_quantity(8,$events,'2026-11-30')===10.0,'count day closes at actual');
check(inventory_timeline_quantity(8,$events,'2026-12-01')===8.0,'later issue retained');
check(inventory_timeline_quantity(8,$events,'2026-11-29')===12.0,'before first checkpoint inferred');
$without=[['date'=>'2026-12-01','kind'=>'delta','delta'=>-2,'order'=>'0']];
check(inventory_timeline_approve(10,$without,'2026-11-30',10)===8.0,'delayed approval applies variance to current');
$newer=array_merge($without,[['date'=>'2026-12-02','kind'=>'count','before'=>10,'actual'=>7,'order'=>'1']]);
check(inventory_timeline_approve(7,$newer,'2026-11-30',10)===7.0,'newer physical count preserved');
$moves=[['date'=>'2026-12-01','kind'=>'delta','delta'=>1000,'order'=>'0'],['date'=>'2026-12-02','kind'=>'delta','delta'=>-250,'order'=>'0']];
check(inventory_timeline_quantity(2750,$moves,'2026-11-30')===2000.0,'base quantities used');
check(inventory_timeline_approve(2750,$moves,'2026-11-30',1500)===2250.0,'later inbound and outbound preserved');
$sameDay=[['date'=>'2026-11-30','kind'=>'delta','delta'=>5,'order'=>'0'],['date'=>'2026-11-30','kind'=>'count','before'=>15,'actual'=>10,'order'=>'1a'],['date'=>'2026-11-30','kind'=>'delta','delta'=>2,'order'=>'1b']];
check(inventory_timeline_quantity(12,$sameDay,'2026-11-30')===12.0,'same-day adjustment after count retained');
check(inventory_timeline_approve(12,$sameDay,'2026-11-30',9)===9.0,'new approval supersedes same-day checkpoint');
foreach(['2026-02-30','oops','2026-12-02'] as $bad){try{inventory_stock_date($bad,'2026-12-01');throw new RuntimeException('invalid date accepted');}catch(InvalidArgumentException $e){}}
check(inventory_stock_date('2026-11-30','2026-12-01')==='2026-11-30','valid past day');
echo "PASS historical stock and delayed count timeline\n";
