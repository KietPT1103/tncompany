<?php
require_once __DIR__.'/../public/api/_lib/payroll_publication.php';
require_once __DIR__.'/../public/api/_lib/payroll_google.php';

function verify_insert($actual,$expected): void {
    if($actual!==$expected) throw new RuntimeException(var_export($actual,true));
}
$config=['prefix'=>'CF','columns'=>['code'=>'A','name'=>'B','role'=>'C','hours'=>'D','weekend'=>'F','total'=>'G','net'=>'H','receipt'=>'I']];
$sheet=['sheetId'=>0,'gridProperties'=>['rowCount'=>100,'columnCount'=>9]];
$rows=[[],['CF-1','A','Thu ngân'],['CF-2','B','Thu ngân'],['CF-3','C','Phục vụ'],
    ['FARM-1','D','Thu ngân'],['FARM-2','E','Thu Ngân Farm'],['','F','Phục vụ']];
$plan=$choices=[];
foreach(['Thu ngân','Phục vụ','Thu ngân'] as $i=>$role) {
    $key='CF-'.($i+4);
    $plan[]=['key'=>$key,'status'=>'missing','name'=>'Test','hours'=>4,'weekend'=>1];
    $choices[]=compact('key','role');
}
$requests=paygoogle_insert_requests($config,$rows,$plan,$choices,$sheet);
$inserts=array_column(array_column($requests,'insertDimension'),'range');
verify_insert(array_column($inserts,'startIndex'),[4,3]);
verify_insert(array_column($inserts,'endIndex'),[5,5]);
$cells=[];
foreach(array_column($requests,'updateCells') as $update) {
    if(isset($update['start'])) $cells[]=$update['rows'][0]['values'][0]['userEnteredValue'];
}
verify_insert(array_column($cells,'formulaValue'),['=G5','=G4','=G5']);
verify_insert(array_column($cells,'stringValue'),['CF-5','Test','Phục vụ','CF-4','Test','Thu ngân','CF-6','Test','Thu ngân']);
foreach(['Thu Ngân Farm','thu ngân','Thu','Thu ngân '] as $bad) {
    try {
        paygoogle_insert_requests($config,$rows,$plan,[['key'=>'CF-4','role'=>$bad]],$sheet);
        throw new RuntimeException('Unexpected role accepted');
    } catch(InvalidArgumentException $e) {}
}
echo "PASS exact roles, store isolation, grouped insertion and net formulas\n";
