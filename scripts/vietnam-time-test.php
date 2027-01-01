<?php
declare(strict_types=1);
require_once __DIR__.'/../public/api/_lib/vietnam_time.php';
foreach (['UTC','Asia/Ho_Chi_Minh'] as $zone) {
    date_default_timezone_set($zone);
    $utc = '2026-12-31 17:00:00';
    $local = '2027-01-01 00:00:00';
    if (vn_utc_range('2027-01-01','2027-01-01') !== [$utc,'2027-01-01 17:00:00']
        || vn_from_utc($utc) !== $local || vn_to_utc($local) !== $utc) {
        throw new RuntimeException("Incorrect year boundary in $zone");
    }
    foreach (['KK20270101-001'=>$local,'XN-123'=>$utc,'DC-123'=>$utc] as $code=>$stored) {
        if (inventory_check_completed_utc($code,$stored) !== $utc) {
            throw new RuntimeException("Incorrect completion for $code");
        }
    }
}
echo "PASS Vietnam calendar and stock movement times\n";
