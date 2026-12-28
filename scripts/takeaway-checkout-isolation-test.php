<?php
declare(strict_types=1);
require_once __DIR__.'/../public/api/_lib/stores.php';
require_once __DIR__.'/../public/api/_lib/takeaway_print_jobs.php';
require_once __DIR__.'/../public/api/_lib/disco_gifts.php';
$pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
function db():PDO {global $pdo;return $pdo;}
function check(bool $ok,string $message):void {if(!$ok)throw new RuntimeException($message);}
class CheckoutResponse extends Exception {public function __construct(public array $payload){parent::__construct();}}
function respond_ok(array $payload,int $status=200):never {throw new CheckoutResponse($payload);}
function respond_error(string $message,int $status):never {throw new RuntimeException($message);}
function auth_has_permission(array $user,string $permission):bool{return true;}
function pos_find_bill_by_checkout_request(string $store,string $request):?string {if($request==='')return null;$q=db()->prepare('SELECT id FROM bills WHERE store_id=? AND checkout_request_id=?');$q->execute([$store,$request]);return $q->fetchColumn()?:null;}
function pos_validate_shift_for_write(...$args):void{}
function pos_next_bill_id(string $store):string {static $number=0;return $store.'-'.++$number;}
function pos_replace_bill_children(...$args):void{}
function ingredient_usage_capture_bill(...$args):void{}
function ingredient_usage_recipe_resolver(){return null;}
function realtime_publish(...$args):void{}
$mapped=0;
function pos_map_bills(array $rows):array {global $mapped,$body;$mapped++;$r=$rows[0];return [['id'=>$r['id'],'storeId'=>$r['store_id'],'status'=>$r['status'],'total'=>$r['total'],'items'=>$body['items']]];}
$pdo->exec('CREATE TABLE stores(id TEXT PRIMARY KEY,name TEXT,created_at DATETIME DEFAULT CURRENT_TIMESTAMP,updated_at DATETIME DEFAULT CURRENT_TIMESTAMP)');
$pdo->exec("INSERT INTO stores(id,name) VALUES('cafe','Cafe'),('cart','Cart'),('disco','Disco 1'),('second','Disco 2')");stores_ensure_schema($pdo);
$pdo->exec('CREATE TABLE bills(id TEXT PRIMARY KEY,store_id TEXT,table_number TEXT,note TEXT,total REAL,subtotal_before_surcharge REAL,surcharge_total REAL,discount_type TEXT,discount_value REAL,discount_amount REAL,status TEXT,payment_method TEXT,cash_received REAL,change_amount REAL,shift_id TEXT,cashier_id TEXT,cashier_name TEXT,order_source TEXT,checkout_request_id TEXT)');
$source=file_get_contents(__DIR__.'/../public/api/pos.php');
$start=strpos($source,"if (\$method === 'POST' && \$resource === 'bills') {");$end=strpos($source,"if (\$method === 'PATCH' && \$resource === 'bills') {",$start);
check($start!==false && $end!==false,'Checkout production block exists');$checkout=substr($source,$start,$end-$start);
function run_checkout(string $store,string $request,?array $items=null,int $total=20000):array {global $checkout;$posStoreId=$store;$method='POST';$resource='bills';$user=['role'=>'user'];$body=['storeId'=>$store,'total'=>$total,'checkoutRequestId'=>$request,'items'=>$items??[['name'=>'Nước','quantity'=>2,'price'=>10000]]];$GLOBALS['body']=$body;try{eval($checkout);}catch(CheckoutResponse $response){return $response->payload;}throw new RuntimeException('Missing response');}
$old=run_checkout('cafe','old-request-123456');
check($old['printQueued']===false && $mapped===0,'Cafe checkout skips queue snapshot mapping');
check($pdo->query("SELECT name FROM sqlite_master WHERE name='takeaway_print_jobs'")->fetchColumn()===false,'Cafe checkout does not create or access takeaway schema');
$same=run_checkout('cafe','old-request-123456');check($same['id']===$old['id'] && $same['printQueued']===false,'Cafe idempotent checkout remains unchanged');
stores_save($pdo,['role'=>'admin'],'cart',['isTakeAway'=>true,'takeawayPrintingEnabled'=>true]);
$new=run_checkout('cart','new-request-123456');check($new['printQueued']===true && count(takeaway_print_list($pdo,'cart'))===3,'Enabled cart atomically saves bill and three jobs');
$again=run_checkout('cart','new-request-123456');check($again['id']===$new['id'] && $again['printQueued']===true && count(takeaway_print_list($pdo,'cart'))===3,'Cart retry does not duplicate bill or print jobs');
echo "PASS production checkout isolation: cafe has no queue side effects; takeaway queue/idempotency work\n";

stores_save($pdo, ['role'=>'admin'], 'disco', ['isTakeAway'=>true, 'takeawayPrintingEnabled'=>true]);
check(stores_find($pdo, 'disco')['discoGiftsEnabled'] === true, 'Disco 1 starts enabled');
check(stores_find($pdo, 'cart')['discoGiftsEnabled'] === false, 'Other counters start disabled');
$pdo->exec("CREATE TABLE categories(id TEXT,name TEXT,counts_as_cup INTEGER,is_hidden INTEGER);
    CREATE TABLE products(store_id TEXT,product_code TEXT,price REAL,is_selling INTEGER,item_type TEXT,category_id TEXT);
    INSERT INTO products VALUES ('disco','coffee',35000,1,'product',NULL),('disco','tea',25000,1,'product',NULL),('disco','premium',40000,1,'product',NULL)");
$paid = ['menuId'=>'coffee', 'name'=>'Cold brew', 'quantity'=>4, 'price'=>35000, 'lineTotal'=>140000];
$gift = ['menuId'=>'tea', 'name'=>'Trà', 'quantity'=>4, 'price'=>0, 'lineTotal'=>0, 'note'=>'Ly tặng', 'giftForMenuId'=>'coffee'];
$promo = run_checkout('disco', 'disco-offer-123456', [$paid,$gift], 140000);
$jobs = takeaway_print_list($pdo,'disco');
check($promo['printQueued'] && count($jobs) === 9, 'Disco 1 prints one receipt and eight cup labels');
check((float) $pdo->query("SELECT total FROM bills WHERE store_id='disco'")->fetchColumn() === 140000.0, 'Only paid cups contribute revenue');
run_checkout('disco', 'disco-offer-123456', [$paid,$gift], 140000);
check(count(takeaway_print_list($pdo,'disco')) === 9, 'Retry does not duplicate gift labels');
foreach ([['disco',array_replace($gift,['quantity'=>5])], ['disco',array_replace($gift,['menuId'=>'premium'])], ['cart',$gift]] as $index=>[$store,$invalid]) {
    try {
        run_checkout($store, "invalid-offer-$index-123456", [$paid,$invalid], 140000);
        throw new LogicException('Invalid gift checkout was accepted');
    } catch (RuntimeException $error) {
        check(str_contains($error->getMessage(), 'ly') || str_contains($error->getMessage(), 'Disco 1'), $error->getMessage());
    }
}
stores_save($pdo, ['role'=>'admin'], 'disco', ['discoGiftsEnabled'=>false]);
$disabledStore = stores_save($pdo, ['role'=>'admin'], 'disco', ['showInRevenue'=>true]);
check($disabledStore['discoGiftsEnabled'] === false, 'Other settings do not reenable the promotion');
check(disco_gifts_draft($disabledStore, [['purchaseId'=>'coffee','giftId'=>'tea','quantity'=>4]]) === [], 'Disabled store discards stale gift choices');
try {
    run_checkout('disco', 'disabled-offer-123456', [$paid,$gift], 140000);
    throw new LogicException('Disabled gift checkout was accepted');
} catch (RuntimeException $error) {
    check(str_contains($error->getMessage(), 'đã tắt'), $error->getMessage());
}
check(run_checkout('disco', 'disco-offer-123456', [$paid,$gift], 140000)['id'] === $promo['id'], 'Previous bill can be retried safely');
check(run_checkout('disco', 'disabled-paid-123456', [$paid], 140000)['printQueued'], 'Regular checkout works while disabled');
check(stores_save($pdo, ['role'=>'admin'], 'disco', ['discoGiftsEnabled'=>true])['discoGiftsEnabled'], 'Promotion can be reenabled');
check(run_checkout('disco', 'reenabled-offer-123456', [$paid,$gift], 140000)['printQueued'], 'Gift checkout works after reenabling');
try {
    stores_save($pdo, ['role'=>'admin'], 'cart', ['discoGiftsEnabled'=>true]);
    throw new LogicException('Another counter enabled Disco 1 promotion');
} catch (DomainException $error) {
    check($error->getCode() === 422, 'Other counters cannot enable the promotion');
}
stores_save($pdo, ['role'=>'admin'], 'second', ['isTakeAway'=>true, 'takeawayPrintingEnabled'=>true]);
check(stores_find($pdo, 'second')['discoGiftsEnabled'] === true, 'Disco 2 starts enabled');
$pdo->exec("INSERT INTO products VALUES ('second','coffee',35000,1,'product',NULL),('second','tea',25000,1,'product',NULL)");
check(run_checkout('second', 'second-offer-123456', [$paid,$gift], 140000)['printQueued'], 'Disco 2 accepts gift checkout');
check(count(takeaway_print_list($pdo,'second')) === 9, 'Disco 2 prints gift cup labels');
check((float) $pdo->query("SELECT total FROM bills WHERE store_id='second'")->fetchColumn() === 140000.0, 'Disco 2 gifts add no revenue');
stores_save($pdo, ['role'=>'admin'], 'second', ['discoGiftsEnabled'=>false]);
check(stores_find($pdo, 'disco')['discoGiftsEnabled'] === true, 'Disabling Disco 2 leaves Disco 1 enabled');
try {
    run_checkout('second', 'second-disabled-123456', [$paid,$gift], 140000);
    throw new LogicException('Disabled Disco 2 gift checkout was accepted');
} catch (RuntimeException $error) {
    check(str_contains($error->getMessage(), 'Quầy Disco 2 đã tắt'), $error->getMessage());
}
echo "PASS Disco 1 and Disco 2 gift checkout, price cap, quantity cap, store isolation, and printing\n";
