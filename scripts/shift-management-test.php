<?php
declare(strict_types=1);
date_default_timezone_set('Asia/Ho_Chi_Minh');
$library=__DIR__.'/../public/api/_lib/shift_management.php';
if (!is_file($library)) throw new RuntimeException('Missing shift management implementation');
require $library;
function check(bool $condition,string $message):void { if(!$condition) throw new RuntimeException($message); }
function rejects(callable $run,int $status):void {
 try { $run(); } catch(ShiftManagementError $e) { check($e->status===$status,$e->getMessage()); return; }
 throw new RuntimeException('Expected rejection '.$status);
}
$pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$pdo->exec("CREATE TABLE cashier_shifts (id TEXT PRIMARY KEY,store_id TEXT,cashier_uid TEXT,cashier_name TEXT,shift_type TEXT,status TEXT,opened_at TEXT,closed_at TEXT,opening_cash REAL,closing_cash REAL,cash_sales REAL,transfer_sales REAL,total_sales REAL,completed_bills INTEGER,cancelled_bills INTEGER,cancelled_amount REAL,income_vouchers REAL,expense_vouchers REAL,net_cash_flow REAL,expected_closing_cash REAL)");
$pdo->exec("CREATE TABLE bills (id TEXT PRIMARY KEY,store_id TEXT,shift_id TEXT,cashier_id TEXT,table_number TEXT,total REAL,status TEXT,payment_method TEXT,created_at TEXT)");
$pdo->exec("CREATE TABLE cash_vouchers (id TEXT PRIMARY KEY,store_id TEXT,shift_id TEXT,amount REAL,voucher_type TEXT,include_in_cash_flow INTEGER,cancelled_at TEXT,happened_at TEXT)");
$pdo->exec("CREATE TABLE cashier_shift_corrections (id INTEGER PRIMARY KEY AUTOINCREMENT,store_id TEXT,shift_id TEXT,actor_id TEXT,actor_name TEXT,reason TEXT,before_json TEXT,after_json TEXT,transfers_json TEXT,created_at TEXT DEFAULT CURRENT_TIMESTAMP)");
$pdo->exec("INSERT INTO cashier_shifts (id,store_id,cashier_uid,cashier_name,shift_type,status,opened_at,closed_at,opening_cash,closing_cash) VALUES ('wrong','cafe','cashier2','Cashier2','shift_2','closed','2026-10-21 17:43:26','2026-10-22 16:48:21',100,500),('correct','cafe','cashier3','Cashier3','shift_3','closed','2026-10-21 17:04:00','2026-10-21 23:00:00',100,300),('other','restaurant','cashier4','Other','shift_3','closed','2026-10-21 17:00:00','2026-10-21 23:00:00',0,0)");
$pdo->exec("INSERT INTO bills VALUES ('yesterday','cafe','wrong','original','T01',200,'completed','cash','2026-10-21 13:00:00'),('today','cafe','wrong','original','T02',300,'completed','transfer','2026-10-22 07:00:00'),('cancelled','cafe','wrong','original','T03',50,'cancelled','cash','2026-10-22 07:10:00')");
$pdo->exec("INSERT INTO cash_vouchers VALUES ('income','cafe','wrong',20,'income',1,NULL,'2026-10-22 14:00:00'),('excluded','cafe','wrong',999,'expense',0,NULL,'2026-10-22 14:00:00'),('void','cafe','wrong',999,'expense',1,'2026-10-22 14:01:00','2026-10-22 14:00:00')");
$admin=['id'=>'admin1','role'=>'admin','display_name'=>'Admin'];
$review=shift_management_review($pdo,'cafe','wrong');
$input=['id'=>'wrong','openedAt'=>'2026-10-22 12:55:00','closedAt'=>'2026-10-22 16:48:21','reason'=>'Correct accidental shift','reviewed'=>true,'reviewToken'=>$review['reviewToken'],'transfers'=>[['billId'=>'yesterday','targetShiftId'=>'correct']]];
rejects(fn()=>shift_management_correct($pdo,'cafe',['id'=>'user','role'=>'user'],$input),403);
rejects(fn()=>shift_management_correct($pdo,'restaurant',$admin,$input),404);
rejects(fn()=>shift_management_correct($pdo,'cafe',$admin,array_replace($input,['reason'=>' '])),422);
rejects(fn()=>shift_management_correct($pdo,'cafe',$admin,array_replace($input,['openedAt'=>'2026-02-30 12:55:00'])),422);
rejects(fn()=>shift_management_correct($pdo,'cafe',$admin,array_replace($input,['closedAt'=>'2026-10-22 10:00:00'])),422);
rejects(fn()=>shift_management_correct($pdo,'cafe',$admin,array_replace($input,['reviewed'=>false])),422);
rejects(fn()=>shift_management_correct($pdo,'cafe',$admin,array_replace($input,['transfers'=>[['billId'=>'yesterday','targetShiftId'=>'other']]])),422);
rejects(fn()=>shift_management_correct($pdo,'cafe',$admin,array_replace($input,['transfers'=>[['billId'=>'today','targetShiftId'=>'correct']]])),422);
rejects(fn()=>shift_management_correct($pdo,'cafe',$admin,array_replace($input,['reviewToken'=>'stale'])),409);
$pdo->exec("UPDATE bills SET total=301 WHERE id='today'");
rejects(fn()=>shift_management_correct($pdo,'cafe',$admin,$input),409);
$pdo->exec("UPDATE bills SET total=300 WHERE id='today'");
$pdo->exec("CREATE TRIGGER fail_audit BEFORE INSERT ON cashier_shift_corrections BEGIN SELECT RAISE(ABORT,'audit unavailable'); END");
try { shift_management_correct($pdo,'cafe',$admin,$input); throw new RuntimeException('Audit failure accepted'); } catch(PDOException $e) {}
check($pdo->query("SELECT shift_id FROM bills WHERE id='yesterday'")->fetchColumn()==='wrong','Transfer rollback failed');
check($pdo->query("SELECT opened_at FROM cashier_shifts WHERE id='wrong'")->fetchColumn()==='2026-10-21 17:43:26','Time rollback failed');
$pdo->exec('DROP TRIGGER fail_audit');
shift_management_correct($pdo,'cafe',$admin,$input);
$source=$pdo->query("SELECT * FROM cashier_shifts WHERE id='wrong'")->fetch();
$target=$pdo->query("SELECT * FROM cashier_shifts WHERE id='correct'")->fetch();
check($source['opened_at']==='2026-10-22 12:55:00' && $source['closed_at']==='2026-10-22 16:48:21','Wrong times');
check((float)$source['total_sales']===300.0 && (float)$source['expected_closing_cash']===120.0,'Source summary wrong');
check((float)$source['cancelled_amount']===50.0 && (int)$source['cancelled_bills']===1,'Cancelled bills lost');
check((float)$target['cash_sales']===200.0 && (float)$target['expected_closing_cash']===300.0,'Target summary wrong');
check((float)$source['closing_cash']===500.0,'Actual handover changed');
check($pdo->query("SELECT cashier_id FROM bills WHERE id='yesterday'")->fetchColumn()==='original','Creator changed');
$audit=$pdo->query('SELECT * FROM cashier_shift_corrections')->fetch();
check($audit['actor_id']==='admin1' && $audit['reason']===$input['reason'],'Missing audit');
check(json_decode($audit['transfers_json'],true)[0]['billId']==='yesterday','Missing transfer audit');
check(shift_is_previous_day('2026-10-21 23:59:59','2026-10-22') && !shift_is_previous_day('2026-10-22 00:00:00','2026-10-22'),'Day boundary wrong');
rejects(fn()=>shift_validate_active_use(['status'=>'open','cashier_uid'=>'cashier2','opened_at'=>'2026-10-21 17:43:26'],['id'=>'cashier2','role'=>'user'],false,'2026-10-22'),409);
shift_validate_active_use(['status'=>'open','cashier_uid'=>'cashier2','opened_at'=>'2026-10-21 17:43:26'],['id'=>'cashier2','role'=>'user'],true,'2026-10-22');
rejects(fn()=>shift_validate_active_use(['status'=>'closed','cashier_uid'=>'cashier2','opened_at'=>'2026-10-22 12:55:00'],['id'=>'cashier2','role'=>'user'],true,'2026-10-22'),409);
rejects(fn()=>shift_validate_active_use(['status'=>'open','cashier_uid'=>'cashier2','opened_at'=>'2026-10-22 12:55:00'],['id'=>'other','role'=>'user'],true,'2026-10-22'),403);
shift_validate_close_preview($source,['cashSales'=>0,'transferSales'=>300,'totalSales'=>300,'completedBills'=>1,'cancelledBills'=>1,'cancelledAmount'=>50,'incomeVouchers'=>20,'expenseVouchers'=>0,'netCashFlow'=>320,'expectedClosingCash'=>120],$source['opened_at']);
rejects(fn()=>shift_validate_close_preview($source,['totalSales'=>500],$source['opened_at']),409);
rejects(fn()=>shift_validate_close_preview($source,[],'2026-10-21 17:43:26'),409);
echo "PASS: correction, authorization, review conflicts, rollback, audit, summaries, stale-day acknowledgement\n";

// Opening cash corrections preserve counted cash and record before/after amounts.
$cashInput=['id'=>'wrong','openedAt'=>$source['opened_at'],'closedAt'=>$source['closed_at'],'openingCash'=>250,'reason'=>'Fix opening cash typo','reviewed'=>true,'reviewToken'=>shift_management_review($pdo,'cafe','wrong')['reviewToken'],'transfers'=>[]];
rejects(fn()=>shift_management_correct($pdo,'cafe',['role'=>'manager'],$cashInput),403);
foreach ([-1,null,'250',true,INF] as $invalid) rejects(fn()=>shift_management_correct($pdo,'cafe',$admin,array_replace($cashInput,['openingCash'=>$invalid])),422);
shift_management_correct($pdo,'cafe',$admin,$cashInput);
$cashShift=shift_management_find($pdo,'cafe','wrong');
check((float)$cashShift['opening_cash']===250.0 && (float)$cashShift['expected_closing_cash']===270.0,'Opening cash summary incorrect');
check((float)$cashShift['closing_cash']===500.0,'Opening correction changed counted cash');
$cashAudit=$pdo->query('SELECT * FROM cashier_shift_corrections ORDER BY id DESC LIMIT 1')->fetch();
check((float)json_decode($cashAudit['before_json'],true)['wrong']['opening_cash']===100.0 && (float)json_decode($cashAudit['after_json'],true)['wrong']['opening_cash']===250.0,'Opening cash audit missing');
rejects(fn()=>shift_management_correct($pdo,'cafe',$admin,$cashInput),409);
echo "PASS: opening cash permissions, validation, recalculation, audit and stale review\n";

// Transfer-linked shifts cannot be corrected into another business day or reverse order.
require_once __DIR__.'/../public/api/_lib/cash_transfers.php';
cash_transfers_ensure_schema($pdo);
$pdo->exec("INSERT INTO cashier_shifts (id,store_id,cashier_uid,shift_type,status,opened_at,closed_at,opening_cash,closing_cash) VALUES ('transfer-source','cafe','a','shift_1','closed','2026-10-20 10:00:00','2026-10-20 16:00:00',100,1100),('transfer-receiver','cafe','b','shift_2','closed','2026-10-20 17:00:00','2026-10-20 23:00:00',100,2100)");
$pdo->exec("INSERT INTO cash_vouchers (id,store_id,shift_id,amount,voucher_type,include_in_cash_flow,happened_at,source_shift_id,transfer_request_id) VALUES ('linked','cafe','transfer-receiver',1000,'income',1,'2026-10-20 18:00:00','transfer-source','linked-request')");
$correction = static function(string $id,string $openedAt) use ($pdo): array {
    return ['id'=>$id,'openedAt'=>$openedAt,'closedAt'=>$id==='transfer-source'?'2026-10-20 16:00:00':'2026-10-20 23:00:00','reason'=>'Test transfer time correction','reviewed'=>true,'reviewToken'=>shift_management_review($pdo,'cafe',$id)['reviewToken'],'transfers'=>[]];
};
rejects(fn()=>shift_management_correct($pdo,'cafe',$admin,$correction('transfer-source','2026-10-19 10:00:00')),422);
check($pdo->query("SELECT opened_at FROM cashier_shifts WHERE id='transfer-source'")->fetchColumn()==='2026-10-20 10:00:00','Cross-day source correction must roll back');
rejects(fn()=>shift_management_correct($pdo,'cafe',$admin,array_replace($correction('transfer-source','2026-10-20 18:00:00'),['closedAt'=>'2026-10-20 22:00:00'])),422);
rejects(fn()=>shift_management_correct($pdo,'cafe',$admin,$correction('transfer-receiver','2026-10-20 09:00:00')),422);
rejects(fn()=>shift_management_correct($pdo,'cafe',$admin,$correction('transfer-receiver','2026-10-19 17:00:00')),422);
check($pdo->query("SELECT opened_at FROM cashier_shifts WHERE id='transfer-receiver'")->fetchColumn()==='2026-10-20 17:00:00','Reversed receiver correction must roll back');
shift_management_correct($pdo,'cafe',$admin,$correction('transfer-source','2026-10-20 09:30:00'));
$pdo->exec("UPDATE cash_vouchers SET cancelled_at='2026-10-20 19:00:00' WHERE id='linked'");
shift_management_correct($pdo,'cafe',$admin,$correction('transfer-source','2026-10-19 10:00:00'));
check($pdo->query("SELECT opened_at FROM cashier_shifts WHERE id='transfer-source'")->fetchColumn()==='2026-10-19 10:00:00','Cancelled transfer should not constrain corrections');
echo "PASS: active transfer day/order correction guards, rollback, same-day correction and cancelled exclusion\n";

// Unassigned invoices may be explicitly assigned outside a closed shift's hours.
$pdo->exec("INSERT INTO bills VALUES ('late','cafe',NULL,'original','T01',309000,'completed','cash','2026-10-29 15:30:44'),('empty','cafe','','original','T02',100,'completed','transfer','2026-10-29 15:31:00'),('foreign','restaurant',NULL,'original','T03',50,'completed','cash','2026-10-29 15:32:00')");
$unassigned=shift_management_unassigned($pdo,'cafe','2026-10-29');
check($unassigned[0]['created_at']==='2026-10-29 22:30:44','The shift editor must display local sale times');
check(array_column($unassigned,'id')===['late','empty'],'Unassigned lookup must include NULL/empty and exclude other stores');
$assign=['id'=>'correct','billIds'=>['late','empty'],'reason'=>'Late customers after close','reviewed'=>true];
rejects(fn()=>shift_management_assign($pdo,'cafe',['role'=>'user'],$assign),403);
rejects(fn()=>shift_management_assign($pdo,'cafe',$admin,array_replace($assign,['reason'=>' '])),422);
rejects(fn()=>shift_management_assign($pdo,'cafe',$admin,array_replace($assign,['reviewed'=>false])),422);
rejects(fn()=>shift_management_assign($pdo,'cafe',$admin,array_replace($assign,['id'=>'other'])),404);
rejects(fn()=>shift_management_assign($pdo,'cafe',$admin,array_replace($assign,['billIds'=>['late','foreign']])),409);
check($pdo->query("SELECT shift_id FROM bills WHERE id='late'")->fetchColumn()===null,'Partial assignment must roll back');
$pdo->exec("CREATE TRIGGER fail_assignment_audit BEFORE INSERT ON cashier_shift_corrections BEGIN SELECT RAISE(ABORT,'audit unavailable'); END");
$closingBeforeFailure=shift_management_find($pdo,'cafe','correct')['closing_cash'];
try { shift_management_assign($pdo,'cafe',$admin,$assign); throw new RuntimeException('Audit failure accepted'); } catch(PDOException $e) {}
check($pdo->query("SELECT shift_id FROM bills WHERE id='late'")->fetchColumn()===null,'Assignment audit rollback failed');
check(shift_management_find($pdo,'cafe','correct')['closing_cash']===$closingBeforeFailure,'Failed assignment must roll back closing cash');
$pdo->exec('DROP TRIGGER fail_assignment_audit');
$before=shift_management_find($pdo,'cafe','correct');
$result=shift_management_assign($pdo,'cafe',$admin,$assign);
$after=shift_management_find($pdo,'cafe','correct');
check($result['movedBills']===2 && (float)$after['total_sales']===309300.0,'Assignment totals incorrect');
check($before['closed_at']===$after['closed_at'] && (float)$after['closing_cash']===(float)$before['closing_cash']+309000,'Assignment must add only completed cash bills to closing cash');
check((float)$after['closing_cash']-(float)$after['expected_closing_cash']===(float)$before['closing_cash']-(float)$before['expected_closing_cash'],'Assignment changed closed shift difference');
$bill=$pdo->query("SELECT * FROM bills WHERE id='late'")->fetch();
check($bill['shift_id']==='correct' && $bill['cashier_id']==='original' && $bill['created_at']==='2026-10-29 15:30:44','Assignment changed invoice provenance');
$audit=$pdo->query('SELECT * FROM cashier_shift_corrections ORDER BY id DESC LIMIT 1')->fetch();
check($audit['reason']===$assign['reason'] && count(json_decode($audit['transfers_json'],true))===2,'Assignment audit missing');
rejects(fn()=>shift_management_assign($pdo,'cafe',$admin,$assign),409);
rejects(fn()=>shift_management_unassigned($pdo,'cafe','2026-02-30'),422);
echo "PASS: unassigned lookup, arbitrary closed target, authorization, conflicts, rollback, totals and audit\n";

// Adding a missing cash bill preserves the counted surplus, including across repeated assignments.
$pdo->exec("INSERT INTO cashier_shifts (id,store_id,status,opened_at,closed_at,opening_cash,closing_cash,expected_closing_cash) VALUES ('surplus','cafe','closed','2026-10-29 08:00:00','2026-10-29 16:00:00',10000,10040,10000),('open-target','cafe','open','2026-10-29 08:00:00',NULL,10000,NULL,10000)");
$pdo->exec("INSERT INTO bills VALUES ('extra-cash','cafe',NULL,'original','T01',60,'completed','cash','2026-10-29 10:00:00'),('extra-transfer','cafe',NULL,'original','T01',90,'completed','transfer','2026-10-29 10:00:00'),('extra-void','cafe',NULL,'original','T01',80,'cancelled','cash','2026-10-29 10:00:00'),('repeat-cash','cafe',NULL,'original','T01',20,'completed','cash','2026-10-29 10:00:00'),('open-cash','cafe',NULL,'original','T01',60,'completed','cash','2026-10-29 10:00:00')");
shift_management_assign($pdo,'cafe',$admin,array_replace($assign,['id'=>'surplus','billIds'=>['extra-cash','extra-transfer','extra-void']]));
$surplus=shift_management_find($pdo,'cafe','surplus');
check((float)$surplus['closing_cash']===10100.0 && (float)$surplus['expected_closing_cash']===10060.0,'10040 closing plus 60 cash must become 10100 with surplus 40');
check((float)$surplus['total_sales']===150.0,'Transfer must count as revenue without changing closing cash');
$audit=$pdo->query('SELECT * FROM cashier_shift_corrections ORDER BY id DESC LIMIT 1')->fetch();
check((float)json_decode($audit['before_json'],true)['surplus']['closing_cash']===10040.0 && (float)json_decode($audit['after_json'],true)['surplus']['closing_cash']===10100.0,'Audit must record closing cash adjustment');
shift_management_assign($pdo,'cafe',$admin,array_replace($assign,['id'=>'surplus','billIds'=>['repeat-cash']]));
$surplus=shift_management_find($pdo,'cafe','surplus');
check((float)$surplus['closing_cash']===10120.0 && (float)$surplus['expected_closing_cash']===10080.0,'Repeated assignment must preserve surplus without double counting');
shift_management_assign($pdo,'cafe',$admin,array_replace($assign,['id'=>'open-target','billIds'=>['open-cash']]));
$open=shift_management_find($pdo,'cafe','open-target');
check($open['closing_cash']===null && (float)$open['expected_closing_cash']===10060.0,'Open shift must not acquire closing cash');
echo "PASS: closed assignment preserves surplus, mixed payment methods, repeated assignment, audit and open shifts\n";
