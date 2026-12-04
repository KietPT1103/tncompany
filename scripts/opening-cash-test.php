<?php
declare(strict_types=1);
require __DIR__.'/../public/api/_lib/opening_cash.php';
foreach ([[0,true,true],[0,false,false],[100,false,true],[-1,true,false],['',true,false],[null,true,false],[INF,true,false],['abc',true,false],['0',true,true]] as [$value,$takeaway,$expected]) {
    if (opening_cash_valid($value,$takeaway)!==$expected) throw new RuntimeException('Opening cash policy mismatch: '.var_export($value,true));
}
echo "PASS opening cash policy\n";
