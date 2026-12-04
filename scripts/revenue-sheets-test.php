<?php
declare(strict_types=1);
require __DIR__.'/../public/api/_lib/revenue_sheets.php';
function verify(bool $ok,string $message): void { if (!$ok) throw new RuntimeException($message); }
function invalid(callable $fn): void { try {$fn();} catch (InvalidArgumentException $e) {return;} throw new RuntimeException('Expected validation error'); }
$config=revsheet_config(['url'=>'https://docs.google.com/spreadsheets/d/test_123/edit#gid=5','tab'=>"Cago '12",'month'=>'2026-12']);
verify($config['spreadsheetId']==='test_123','extract spreadsheet ID');
invalid(fn()=>revsheet_config(['url'=>'https://evil.com/spreadsheets/d/test/edit','tab'=>'Tab','month'=>'2026-12']));
invalid(fn()=>revsheet_config(['url'=>$config['url'],'tab'=>'Tab','month'=>'2026-13']));
invalid(fn()=>revsheet_config(['url'=>$config['url'],'tab'=>'','month'=>'2026-12']));
verify(revsheet_date('05/12/2026')==='2026-12-05','Vietnamese date');
verify(revsheet_date('2026-12-05')==='2026-12-05','ISO date');
verify(revsheet_date(46361)==='2026-12-05','Google serial date');
verify(revsheet_date('31/02/2026')===null,'invalid date is not normalized silently');
$base=['store_id'=>'cart','status'=>'closed','shift_type'=>'single','business_date'=>'2026-12-05','cycle_closed_at'=>'2026-12-06 02:00:00','cycle_id'=>'cycle','closed_at'=>'2026-12-06 02:00:00'];
$shifts=[array_merge($base,['id'=>'s1','opened_at'=>'2026-12-05 23:00:00','opening_cash'=>0,'closing_cash'=>405000]),array_merge($base,['id'=>'s2','opened_at'=>'2026-12-06 01:00:00','opening_cash'=>0,'closing_cash'=>204000])];
$bills=[['shift_id'=>'s1','status'=>'completed','payment_method'=>'cash','total'=>400000],['shift_id'=>'s1','status'=>'completed','payment_method'=>'transfer','total'=>195000],['shift_id'=>'s2','status'=>'completed','payment_method'=>'cash','total'=>100000],['shift_id'=>'s2','status'=>'cancelled','payment_method'=>'cash','total'=>999999]];
$vouchers=[['shift_id'=>'s2','source_shift_id'=>'s1','voucher_type'=>'income','amount'=>100000,'include_in_cash_flow'=>1,'cancelled_at'=>null],['shift_id'=>'s2','source_shift_id'=>null,'voucher_type'=>'expense','amount'=>1000,'include_in_cash_flow'=>1,'cancelled_at'=>null],['shift_id'=>'s2','source_shift_id'=>null,'voucher_type'=>'income','amount'=>3000,'include_in_cash_flow'=>1,'cancelled_at'=>null],['shift_id'=>'s1','voucher_type'=>'expense','amount'=>777,'include_in_cash_flow'=>0,'cancelled_at'=>null],['shift_id'=>'s1','voucher_type'=>'expense','amount'=>888,'include_in_cash_flow'=>1,'cancelled_at'=>'2026-12-05']];
$days=revsheet_days($shifts,$bills,$vouchers);
verify(count($days)===1 && $days[0]['date']==='2026-12-05','overnight stays on business date');
verify($days[0]['values']===[695000.0,195000.0,1000.0,3000.0,7000.0],'cash, transfer, vouchers, surplus exclude internal transfers');
verify($days[0]['ready'],'closed cycle ready');
$shifts[1]['status']='open';verify(!revsheet_days($shifts,$bills,$vouchers)[0]['ready'],'open shift never exported');
$shifts[1]['status']='closed';$shifts[0]['cycle_closed_at']=null;verify(!revsheet_days($shifts,$bills,$vouchers)[0]['ready'],'unfinalized cycle never exported');
$legacy=[['id'=>'l','store_id'=>'cafe','opened_at'=>'2026-12-05 08:00:00','status'=>'closed','shift_type'=>'shift_1','opening_cash'=>100,'closing_cash'=>90]];
verify(!revsheet_days($legacy,[],[])[0]['ready'],'cafe waits for final shift');
$legacy[0]['shift_type']='shift_3';verify(revsheet_days($legacy,[],[])[0]['values'][4]===-10.0,'shortage remains signed');
$days[0]['ready']=true;
$header=['Date','Doanh thu máy','Chuyển khoản','Chi','Thu','Tiền dư','Tiền bàn giao'];
invalid(fn()=>revsheet_write_plan($config,$days,[['Date','Other data'],['05/12/2026']]));
$plan=revsheet_write_plan($config,$days,[$header,['04/12/2026'],[46361]]);
verify($plan['data']===[['range'=>"'Cago ''12'!B3:F3",'values'=>[[695000.0,195000.0,1000.0,3000.0,7000.0]]]],'only B:F numeric values; dates and G formula preserved');
verify(revsheet_write_plan($config,$days,[$header,['05/12/2026'],['05/12/2026']])['errors']!==[],'duplicate dates blocked');
verify(revsheet_write_plan($config,$days,[$header])['data']===[],'missing date never guessed or appended');
$calls=[];revsheet_write($config,$plan['data'],function($c,$suffix,$method,$body)use(&$calls){$calls[]=[$suffix,$method,$body];return [];});
verify($calls[0]===['/values:batchUpdate','POST',['valueInputOption'=>'RAW','data'=>$plan['data']]],'RAW values sent through Google batch transport');
echo "PASS revenue Sheet config, date matching, overnight aggregation, transfers, readiness and numeric write ranges\n";
