<?php
declare(strict_types=1);
require __DIR__.'/revenue-sheets-storage-test.php';
require_once __DIR__.'/../public/api/_lib/payroll_google.php';
final class ApiResponse extends Exception {
    public function __construct(public int $status,public array $data) {parent::__construct('HTTP '.$status);}
}
function db(): PDO {global $p;return $p;}
function respond_ok(array $data=[]): never {throw new ApiResponse(200,$data);}
function respond_error(string $message,int $status=400): never {throw new ApiResponse($status,['error'=>$message]);}
function auth_current_user(): ?array {global $testUser;return $testUser;}
function stores_find(PDO $pdo,string $store): ?array {return $store==='cart'?['id'=>'cart']:null;}
function read_json_body(): array {global $requestBody;return $requestBody;}
// Exercise the real role gate and endpoint body without loading deployment credentials or sessions.
$auth=file_get_contents(__DIR__.'/../public/api/_lib/auth.php');
$start=strpos($auth,'function auth_require(array');$end=strpos($auth,'function auth_has_permission(',$start);
eval(substr($auth,$start,$end-$start));
$endpoint=file_get_contents(__DIR__.'/../public/api/revenue-sheets.php');
$endpoint=preg_replace('/^require_once .*;\R/m','',$endpoint);
$endpoint=str_replace("require_once __DIR__.'/_lib/payroll_google.php';",'',$endpoint);
$endpoint=substr($endpoint,strpos($endpoint,'declare(strict_types=1);'));
function request_api(?string $role,string $method,array $query,array $input,int $expected): array {
    global $testUser,$requestBody,$endpoint;
    $testUser=$role===null?null:['id'=>'test','role'=>$role];$requestBody=$input;
    $_SERVER['REQUEST_METHOD']=$method;$_GET=$query;
    try {eval($endpoint);}catch(ApiResponse $response){expect($response->status===$expected,'Expected '.$expected.' got '.$response->status.' '.json_encode($response->data));return $response->data;}
    throw new RuntimeException('Endpoint did not respond');
}
$query=['storeId'=>'cart','month'=>'2026-12'];
request_api(null,'GET',$query,[],401);
foreach (['user','manager','bartender'] as $role) foreach (['GET','POST'] as $method) request_api($role,$method,$query,['action'=>'sync'],403);
request_api('admin','DELETE',$query,[],405);
request_api('admin','GET',['storeId'=>'cart','month'=>'2026-13'],[],422);
request_api('admin','GET',['storeId'=>'missing','month'=>'2026-12'],[],404);
$state=request_api('admin','GET',$query,[],200);
expect($state['config']['tab']==='Tháng 12' && array_column($state['days'],null,'date')['2026-12-05']['values'][0]===594000.0,'admin gets scoped config and day state');
request_api('admin','POST',['storeId'=>'cart','month'=>'2026-11'],['action'=>'sync'],422);
request_api('admin','POST',$query,['action'=>'save','config'=>['url'=>'https://evil.example/spreadsheets/d/x','tab'=>'December']],422);
request_api('admin','POST',$query,['action'=>'bad'],422);
$credentials=getenv('PAYROLL_GOOGLE_CREDENTIALS');
putenv('PAYROLL_GOOGLE_CREDENTIALS=/missing-revenue-test-credentials.json');
$state=request_api('admin','POST',$query,['action'=>'save','config'=>['url'=>'https://docs.google.com/spreadsheets/d/test/edit','tab'=>'Tháng 12'],'enabled'=>false],200);
expect(!$state['enabled'],'admin can stop automatic sync while Google is unavailable');
if($credentials===false)putenv('PAYROLL_GOOGLE_CREDENTIALS');else putenv('PAYROLL_GOOGLE_CREDENTIALS='.$credentials);
echo "PASS revenue Sheet API authentication, admin role gate, month/store validation and read state\n";
