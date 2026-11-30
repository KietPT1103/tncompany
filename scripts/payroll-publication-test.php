<?php
declare(strict_types=1);
require_once __DIR__.'/../public/api/_lib/payroll_publication.php';
require_once __DIR__.'/../public/api/_lib/payroll_google.php';
function check($value, string $message): void { if (!$value) throw new RuntimeException($message); }
$hourly=['employee_code'=>'001','salary_type'=>'hourly','employee_name'=>'A','total_hours'=>12.5,'weekend_hours'=>2,'salary'=>190000];
check(paypub_hourly($hourly), 'hourly included');
check(!paypub_hourly($hourly+['monthly_salary'=>8000000]) === false, 'explicit hourly preserved');
check(!paypub_hourly(array_replace($hourly,['salary_type'=>'monthly'])), 'monthly excluded');
$config=['prefix'=>'CF','columns'=>['code'=>'A','hours'=>'C','weekend'=>'E','total'=>'F','net'=>'G']];
$rows=[['Mã'],['CF-001','',12.5,'',2,190000,140000],['FARM-001','','','','',900,900]];
$plan=paypub_plan([$hourly],$rows,$config);
check($plan[0]['row']===2 && $plan[0]['key']==='CF-001','store and leading zeroes preserved');
$result=paypub_compare($plan,$rows,$config);
check($result[0]['status']==='matched' && $result[0]['advance']===50000.0,'advance inferred');
$rows[1][5]='#REF!';
check(paypub_compare($plan,$rows,$config)[0]['status']==='error','formula errors not zero');
$rows[]=['CF-001'];
check(paypub_plan([$hourly],$rows,$config)[0]['status']==='duplicate','duplicate sheet keys blocked');
check(paypub_plan([$hourly,$hourly],[],$config)[0]['status']==='duplicate','duplicate source codes blocked');
check(paypub_plan([array_replace($hourly,['salary_type'=>'monthly'])],[],$config)===[],'monthly excluded from plan');
check(paypub_plan([$hourly],[],$config)[0]['status']==='missing','new employees surfaced');
check(paypub_salary($hourly+['hourly_rate'=>15000,'hourly_multiplier'=>1])===190000.0,'salary recomputed with weekend and thousand rounding');
$adjusted=$hourly+['hourly_rate'=>15000,'hourly_multiplier'=>2,'shifts_json'=>json_encode([['isValid'=>true,'hours'=>2,'hourlyRateOverride'=>20000]]),'allowances_json'=>json_encode([['amount'=>50000]]),'deductions_json'=>json_encode([['amount'=>10000]])];
check(paypub_salary($adjusted)===439000.0,'override rates, multiplier and adjustments match web calculation');
check(paypub_salary($hourly+['hourly_rate'=>15000,'attendance_bonus_enabled'=>1,'attendance_bonus_amount'=>50000,'attendance_bonus_days'=>0])===240000.0,'attendance bonus included');
check(!paypub_hourly(paypub_hydrate($hourly,['salary_type'=>'monthly'])),'monthly employee profile excluded like admin UI');
$hydrated=paypub_hydrate($hourly,['salary_type'=>'hourly','allowances_json'=>'[{"name":"Meal","amount":30000}]']);
check(paypub_salary($hydrated+['hourly_rate'=>15000])===220000.0,'profile allowances match displayed payroll');
$valid=['url'=>'https://docs.google.com/spreadsheets/d/example123456/edit','tab'=>"Đợt 2",'prefix'=>'CF','columns'=>['code'=>'A','name'=>'B','role'=>'C','hours'=>'D','weekend'=>'F','total'=>'G','net'=>'H']];
check(paypub_config($valid)['spreadsheetId']==='example123456','valid sheet configuration');
try {paypub_config(array_replace($valid,['url'=>'https://attacker.test/spreadsheets/d/123'])); throw new RuntimeException('external host accepted');} catch(InvalidArgumentException $e) {}
try {paypub_config(array_replace($valid,['columns'=>array_replace($valid['columns'],['hours'=>'A'])])); throw new RuntimeException('duplicate columns accepted');} catch(InvalidArgumentException $e) {}
$writes=[];
paygoogle_write_hours($valid,paypub_plan([$hourly], [['header'],['CF-001']], $config),function($cfg,$suffix,$method,$body)use(&$writes){$writes=$body;return [];});
check($writes['valueInputOption']==='RAW' && count($writes['data'])===2,'write only two hour cells');
check($writes['data'][0]['range']==="'Đợt 2'!D2" && $writes['data'][1]['range']==="'Đợt 2'!F2",'mapped ranges preserve salary formulas');
echo "PASS payroll matching, duplicates, monthly exclusion, formula errors and advances\n";
