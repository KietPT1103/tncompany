<?php
declare(strict_types=1);
require_once __DIR__.'/../public/api/_lib/payroll_publication.php';
require_once __DIR__.'/../public/api/_lib/payroll_google.php';
function check($v,$m){if(!$v)throw new RuntimeException($m);}
function rejects(callable $f){try{$f();}catch(InvalidArgumentException $e){return;}throw new RuntimeException('Expected rejection');}
$c=['url'=>'https://docs.google.com/spreadsheets/d/example/edit','tab'=>"Luong '2",'prefix'=>'CF','columns'=>['code'=>'A','name'=>'B','role'=>'C','hours'=>'D','weekend'=>'F','total'=>'G','net'=>'H','receipt'=>'I']];
$e=['id'=>'entry-1','employee_code'=>'007','salary_type'=>'hourly','employee_name'=>'A','total_hours'=>1,'weekend_hours'=>0,'salary'=>1000];
$r=[['Header'],['CF-007','','','','','','','','x'],['OTHER-007']];
check(paypub_receipts([$e],$r,$c)[0]['checked']===true,'reads x');
check(paypub_receipts([$e],$r,$c)[0]['entryId']==='entry-1','entry id binding');
check(paypub_config($c)['columns']['receipt']==='I','receipt config retained');
$old=$c;unset($old['columns']['receipt']);check(!isset(paypub_config($old)['columns']['receipt']),'old configs valid');
$bad=$c;$bad['columns']['receipt']='D';rejects(fn()=>paypub_config($bad));
$sent=[];$send=function($cfg,$suffix,$method,$body)use(&$sent){$sent=$body;return [];};
paygoogle_write_receipt($c,[$e],$r,'entry-1',false,$send);
check($sent['data']===[['range'=>"'Luong ''2'!I2",'values'=>[['']]]],'only receipt cell cleared');
$r[1][8]='';paygoogle_write_receipt($c,[$e],$r,'entry-1',true,$send);
check($sent['data'][0]['values']===[['x']],'checked writes lowercase x');
rejects(fn()=>paygoogle_write_receipt($c,[$e],$r,'foreign-entry',true,$send));
rejects(fn()=>paygoogle_write_receipt($c,[$e],array_merge($r,[['CF-007']]),'entry-1',true,$send));
rejects(fn()=>paygoogle_write_receipt($c,[$e,$e],$r,'entry-1',true,$send));
rejects(fn()=>paygoogle_write_receipt($c,[$e],[],'entry-1',true,$send));
rejects(fn()=>paygoogle_write_receipt($old,[$e],$r,'entry-1',true,$send));
$r[1][8]='Signed by A';rejects(fn()=>paygoogle_write_receipt($c,[$e],$r,'entry-1',false,$send));
rejects(fn()=>paygoogle_write_receipt($c,[$e],$r,'entry-1',true,$send));
$r[1][8]='=IF(TRUE,"x","")';rejects(fn()=>paygoogle_write_receipt($c,[$e],$r,'entry-1',false,$send));
$requests=[];
$read=function($cfg,$suffix)use(&$requests){$requests[]=$suffix;return str_contains($suffix,'valueRenderOption=FORMULA')?['values'=>[[],['=IF(TRUE,"x","")']]]:['values'=>[['Header'],['CF-007']]];};
$mixed=paygoogle_receipt_rows($c,$read);
check($mixed[1][0]==='CF-007','uses evaluated sync keys');
check($mixed[1][8]==='=IF(TRUE,"x","")','preserves receipt formula for protection');
check(str_contains(rawurldecode($requests[1]),'!I1:I5000'),'reads formulas only in receipt column');
echo "PASS payroll receipt mapping, config, duplicate protection and single-cell writes\n";
