<?php
declare(strict_types=1);

function inventory_stock_today(): string {
    return (new DateTimeImmutable('now',new DateTimeZone('Asia/Ho_Chi_Minh')))->format('Y-m-d');
}
/** Finalized physical counts close the affected stock dates. Resolve missing documents while the count is still draft. */
function inventory_stock_require_open_date(PDO $pdo,string $storeId,string $ingredientId,string $date): void {
    $exists=$pdo->query($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'
        ? "SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='inventory_checks'"
        : "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='inventory_checks'")->fetchColumn();
    if(!$exists) return;
    $q=$pdo->prepare('SELECT c.check_date FROM inventory_checks c JOIN inventory_check_items ci ON ci.check_id=c.id WHERE c.store_id=:store AND ci.ingredient_id=:ingredient AND c.status="completed" AND ci.is_counted=1 AND c.check_date>=:date AND c.check_code NOT LIKE "DC-%" AND c.check_code NOT LIKE "XN-%" ORDER BY c.check_date DESC LIMIT 1'.($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':''));
    $q->execute(['store'=>$storeId,'ingredient'=>$ingredientId,'date'=>$date]);
    $closed=$q->fetchColumn();
    if($closed!==false) throw new RuntimeException('Mặt hàng đã chốt kiểm kho ngày '.$closed.'. Không thể thay đổi nhập/xuất trước hoặc trong ngày đã chốt; hãy điều chỉnh tồn ở ngày đang mở.');
}
function inventory_stock_date(string $value,?string $today=null): string {
    $today=$today ?? inventory_stock_today();
    $date=DateTimeImmutable::createFromFormat('!Y-m-d',$value);
    if(!$date || $date->format('Y-m-d')!==$value || $value>$today) throw new InvalidArgumentException('Ngày tồn kho không hợp lệ hoặc ở tương lai.');
    return $value;
}
/** Movements occur before the end-of-day checkpoints; same-day checkpoints follow approval order. */
function inventory_timeline_sorted(array $events): array {
    usort($events,static fn($a,$b)=>strcmp($a['date'].'|'.$a['order'],$b['date'].'|'.$b['order']));
    return $events;
}
function inventory_timeline_quantity(float $current,array $events,string $date): float {
    $events=inventory_timeline_sorted($events); $priorDelta=0.0; $opening=null;
    foreach($events as $event) {
        if($event['kind']==='count') { $opening=(float)$event['before']-$priorDelta; break; }
        $priorDelta+=(float)$event['delta'];
    }
    $quantity=$opening ?? ($current-$priorDelta);
    foreach($events as $event) {
        if($event['date']>$date) break;
        $quantity=$event['kind']==='count'?(float)$event['actual']:$quantity+(float)$event['delta'];
    }
    return round($quantity,3);
}
function inventory_timeline_approve(float $current,array $events,string $date,float $actual): float {
    $before=inventory_timeline_quantity($current,$events,'9999-12-31');
    // Preserve the inferred opening balance when inserting the first physical checkpoint.
    $system=inventory_timeline_quantity($current,$events,$date);
    $events[]=['date'=>$date,'kind'=>'count','before'=>$system,'actual'=>$actual,'order'=>'1~'];
    $after=inventory_timeline_quantity($current,$events,'9999-12-31');
    return round($current+$after-$before,3);
}
/** Posted receipt movements are already in base units; cancelled/deleted receipts retain their audit movements. */
function inventory_stock_events(PDO $pdo,string $storeId,string $excludeCheckId=''): array {
    $events=[];
    $add=static function(string $id,array $event)use(&$events){$events[$id][]=$event;};
    $hasMovements=(bool)$pdo->query($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'
        ? "SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='inventory_stock_movements'"
        : "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='inventory_stock_movements'")->fetchColumn();
    if($hasMovements) {
        $q=$pdo->prepare('SELECT m.ingredient_id,r.receipt_date,SUM(m.quantity) quantity FROM inventory_stock_movements m JOIN inventory_receipts r ON r.id=m.receipt_id WHERE r.store_id=:store AND m.ingredient_id IS NOT NULL GROUP BY m.ingredient_id,r.receipt_date');
        $q->execute(['store'=>$storeId]);
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row) $add((string)$row['ingredient_id'],['date'=>$row['receipt_date'],'kind'=>'delta','delta'=>(float)$row['quantity'],'order'=>'0receipt']);
    }
    // Legacy posted receipts predate the receipt movement audit table.
    $q=$pdo->prepare('SELECT ri.ingredient_id,r.receipt_date,SUM(ri.quantity) quantity FROM inventory_receipt_items ri JOIN inventory_receipts r ON r.id=ri.receipt_id WHERE r.store_id=:store AND r.status="completed" AND ri.ingredient_id IS NOT NULL'.($hasMovements?' AND NOT EXISTS(SELECT 1 FROM inventory_stock_movements m WHERE m.receipt_id=r.id)':'').' GROUP BY ri.ingredient_id,r.receipt_date');
    $q->execute(['store'=>$storeId]);
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row) $add((string)$row['ingredient_id'],['date'=>$row['receipt_date'],'kind'=>'delta','delta'=>(float)$row['quantity'],'order'=>'0legacy']);
    $q=$pdo->prepare('SELECT ii.ingredient_id,i.issue_date,SUM(COALESCE(ii.base_quantity,ii.stock_before-ii.stock_after,ii.quantity)) quantity FROM inventory_issue_items ii JOIN inventory_issues i ON i.id=ii.issue_id WHERE i.store_id=:store AND i.status="completed" AND ii.stock_before IS NOT NULL GROUP BY ii.ingredient_id,i.issue_date');
    $q->execute(['store'=>$storeId]);
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row) $add((string)$row['ingredient_id'],['date'=>$row['issue_date'],'kind'=>'delta','delta'=>-(float)$row['quantity'],'order'=>'0issue']);
    $q=$pdo->prepare('SELECT ci.id item_id,ci.ingredient_id,ci.system_quantity,ci.actual_quantity,ci.variance_quantity,c.check_code,c.check_date,c.completed_at,c.id FROM inventory_check_items ci JOIN inventory_checks c ON c.id=ci.check_id WHERE c.store_id=:store AND c.status="completed" AND ci.is_counted=1 AND c.id<>:exclude');
    $q->execute(['store'=>$storeId,'exclude'=>$excludeCheckId]);
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $adjustment=str_starts_with($row['check_code'],'DC-') || str_starts_with($row['check_code'],'XN-');
        $add((string)$row['ingredient_id'],['date'=>$row['check_date'],'kind'=>$adjustment?'delta':'count','delta'=>(float)$row['variance_quantity'],'before'=>(float)$row['system_quantity'],'actual'=>(float)$row['actual_quantity'],'order'=>'1'.($row['completed_at'] ?? '').str_pad((string)$row['item_id'],20,'0',STR_PAD_LEFT)]);
    }
    return $events;
}
