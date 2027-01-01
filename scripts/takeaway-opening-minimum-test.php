<?php
declare(strict_types=1);
require __DIR__.'/takeaway-business-shifts-test.php';
require_once __DIR__.'/../public/api/_lib/stores.php';

$store = ['id'=>'cart', 'address'=>'', 'is_active'=>1, 'deleted_at'=>null, 'is_take_away'=>1, 'takeaway_printing_enabled'=>0, 'takeaway_shift_enabled'=>1];
foreach (['Disco 20', 'Disco 10', 'Bậu 2', 'Cà Go 2', 'La Cà 2', 'Lóc Cóc 2', 'Lẩu', 'Bakery'] as $name) {
    check(opening_cash_reserve('cart', $name) === null, "Unexpected opening rule for $name");
    check(!stores_map($store + ['name'=>$name])['checksOpeningCash'], "Unexpected POS check for $name");
}

// Disco 1: a short count must not become the next shift's opening balance.
$p->exec("UPDATE stores SET name='Disco 1' WHERE id='cart'");
$firstId = $next['item']['id'];
$p->exec("UPDATE cashier_shifts SET opening_cash=1000000 WHERE id='$firstId';
    INSERT INTO bills VALUES('disco-cash','cart','$firstId',535000,'completed','cash','2026-11-13 06:30:00');
    INSERT INTO cash_vouchers VALUES('expense','cart','$firstId',610000,'expense',1,NULL,'2026-11-13 07:00:00',NULL)");
takeaway_shift_close($p,'cart',$firstId,['role'=>'user','id'=>'u1'],closing($p,$firstId,925000),'2026-11-13 08:00:00');
$openSlot = fn(int $n, int $cash) => takeaway_shift_open($p,'cart','u'.$n,'Cashier',
    ['openingCash'=>$cash,'deviceId'=>'test'],'2026-11-13 '.($n===2?'09':'12').':00:00');
foreach ([0, 909000, 924999] as $amount) {
    try {
        $openSlot(2, $amount);
        throw new RuntimeException('Opened shift below the carry-over minimum');
    } catch (ShiftManagementError $error) {
        check($error->status === 409 && str_contains($error->getMessage(), '925.000 đ'), 'Show the required opening balance');
    }
    check(!$p->inTransaction(), 'Rejected opening releases the transaction');
}
$setName = $p->prepare("UPDATE stores SET name=? WHERE id='cart'");
foreach (['Disco 1'=>1000000, 'Bậu'=>1000000, 'Cà Go'=>500000, 'La Cà'=>300000, 'Lóc Cóc'=>0, 'Disco 2'=>1000000] as $name=>$reserve) {
    $setName->execute([$name]);
    check(stores_map($store + ['name'=>$name])['checksOpeningCash'], "Missing POS check for $name");
    check(opening_cash_reserve('cart', $name) === $reserve, "Wrong reserve for $name");
    check(shift_tracks_till('cart', $name) === ($reserve > 0), "Unexpected report change for $name");
    reject(fn()=>$openSlot(2,909000),409);
}
$setName->execute(['Disco 1']);
$p->exec("UPDATE cashier_shifts SET closing_cash=909000 WHERE id='$firstId'");
reject(fn()=>$openSlot(2,909000),409);
$p->exec("UPDATE cashier_shifts SET closing_cash=925000 WHERE id='$firstId'");
$secondId = $openSlot(2,925000)['item']['id'];
$p->exec("INSERT INTO bills VALUES('net-cash','cart','$secondId',450000,'completed','cash','2026-11-13 10:00:00')");
takeaway_shift_close($p,'cart',$secondId,['role'=>'user','id'=>'u2'],closing($p,$secondId,1375000),'2026-11-13 11:00:00');
reject(fn()=>$openSlot(3,999999),409);
$p->exec("UPDATE cashier_shifts SET opening_cash=425000, closing_cash=875000 WHERE id='$secondId'");
$cycle = takeaway_shift_info($p, $secondId)['cycle_id'];
check(takeaway_opening_minimum($p, 'cart', $cycle, 3, 500000) === 875000.0, 'Cà Go carries the full closing count above 500k');
check(takeaway_opening_minimum($p, 'cart', $cycle, 3, 0) === 425000.0, 'No fixed reserve keeps the previous float');
$p->exec("UPDATE cashier_shifts SET opening_cash=925000, closing_cash=1375000 WHERE id='$secondId'");
reject(fn()=>$openSlot(3,1000000),409);
$setName->execute(['Lóc Cóc']);
check(!stores_map($store + ['name'=>'Lóc Cóc'])['keepsClosingCash'], 'Lóc Cóc keeps its original policy');
$third = $openSlot(3,925000);
$thirdId = $third['item']['id'];
takeaway_shift_close($p,'cart',$thirdId,['role'=>'user','id'=>'u3'],closing($p,$thirdId,1100000),'2026-11-13 16:00:00');

foreach (['Disco 1','Disco 2','Bậu','Cà Go','La Cà'] as $index=>$name) {
    $setName->execute([$name]);
    check(stores_map($store + ['name'=>$name])['keepsClosingCash'], "Missing POS warning for $name");
    $date = '2026-11-'.(14 + $index);
    $open = fn(int $n, int $cash) => takeaway_shift_open($p,'cart','u'.$n,'Cashier',
        ['openingCash'=>$cash,'deviceId'=>'test'],sprintf('%s %02d:00:00', $date, $n*4+2));
    $close = fn(int $n, string $id, int $cash) => takeaway_shift_close($p,'cart',$id,
        ['role'=>'user','id'=>'u'.$n],closing($p,$id,$cash),sprintf('%s %02d:00:00', $date, $n*4+5));

    $first = $open(1,880000);
    check(!$first['alreadyOpen'], "$name allows lower cash on a new day");
    $close(1, $first['item']['id'], 880000);
    reject(fn()=>$open(2,800000),409);
    $second = $open(2,880000);
    $close(2, $second['item']['id'], 1200000);
    reject(fn()=>$open(3,1199999),409);
    $third = $open(3,1200000);
    $close(3, $third['item']['id'], 1200000);
}
echo "PASS opening checks for five full-count stores, new day and unrelated stores\n";
