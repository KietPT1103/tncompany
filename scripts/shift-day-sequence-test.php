<?php
declare(strict_types=1);
require __DIR__.'/takeaway-business-shifts-test.php';
// The next cycle has only slot 1: slot 3 must not skip slot 2.
reject(fn()=>takeaway_shift_open($p,'cart','u3','Three',$input,'2026-11-13 06:50:00'),409);
// A new slot must never inherit yesterday's business date.
reject(fn()=>takeaway_shift_open($p,'cart','u2','Two',$input,'2026-11-14 19:43:41'),409);
$p->exec("INSERT INTO user_takeaway_shifts VALUES('replacement','cart',1)");
reject(fn()=>takeaway_shift_open($p,'cart','replacement','One',$input,'2026-11-14 06:00:00'),409);
check(takeaway_shift_open($p,'cart','u1','One',$input,'2026-11-14 00:01:00')['alreadyOpen'], 'Existing overnight shift remains available for closing');
takeaway_shift_close($p,'cart',$next['item']['id'],['role'=>'user','id'=>'u1'],closing($p,$next['item']['id'],100),'2026-11-14 02:07:35');
reject(fn()=>takeaway_shift_open($p,'cart','u2','Two',$input,'2026-11-14 19:43:41'),409);
$newDay=takeaway_shift_open($p,'cart','u1','One',$input,'2026-11-14 06:35:00');
$newInfo=takeaway_shift_info($p,$newDay['item']['id']);
check($newInfo['business_date']==='2026-11-14' && $newInfo['shift_number']===1, 'New day starts at slot 1 with its own business date');
check(takeaway_shift_info($p,$next['item']['id'])['cycle_closed_at']!==null, 'Stale idle cycle is finalized when starting new day');
reject(fn()=>takeaway_shift_open($p,'cart','u2','Two',$input,'2026-11-14 06:36:00'),409);
takeaway_shift_close($p,'cart',$newDay['item']['id'],['role'=>'user','id'=>'u1'],closing($p,$newDay['item']['id'],100),'2026-11-14 11:54:00');
$newSecond=takeaway_shift_open($p,'cart','u2','Two',$input,'2026-11-14 11:55:00');
check(takeaway_shift_info($p,$newSecond['item']['id'])['business_date']==='2026-11-14', 'Slot 2 reports against current business date');
echo "PASS shift day and sequence guards\n";
