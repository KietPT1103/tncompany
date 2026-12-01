<?php
declare(strict_types=1);

function paygoogle_credentials(): array {
    $path=getenv('PAYROLL_GOOGLE_CREDENTIALS') ?: '';
    if(!$path || !is_file($path)) throw new RuntimeException('Chưa cấu hình PAYROLL_GOOGLE_CREDENTIALS trên máy chủ.');
    $data=json_decode(file_get_contents($path),true);
    if(empty($data['client_email']) || empty($data['private_key'])) throw new RuntimeException('Tệp tài khoản Google không hợp lệ.');
    return $data;
}
function paygoogle_http(string $url,string $method,array $headers,?string $body=null): array {
    $curl=curl_init($url); curl_setopt_array($curl,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_HTTPHEADER=>$headers,CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>40]);
    if($body!==null) curl_setopt($curl,CURLOPT_POSTFIELDS,$body);
    $response=curl_exec($curl); $status=curl_getinfo($curl,CURLINFO_HTTP_CODE); curl_close($curl);
    if($response===false || $status<200 || $status>=300) throw new RuntimeException('Google Sheet chưa truy cập được (HTTP '.$status.'). Kiểm tra quyền chỉnh sửa và cấu hình API.');
    $data=json_decode($response,true); if(!is_array($data)) throw new RuntimeException('Google trả về dữ liệu không hợp lệ.'); return $data;
}
function paygoogle_token(): string {
    static $token=null; if($token) return $token;
    $credentials=paygoogle_credentials(); $base=fn($v)=>rtrim(strtr(base64_encode($v),'+/','-_'),'=');
    $unsigned=$base(paypub_json(['alg'=>'RS256','typ'=>'JWT'])).'.'.$base(paypub_json(['iss'=>$credentials['client_email'],'scope'=>'https://www.googleapis.com/auth/spreadsheets','aud'=>'https://oauth2.googleapis.com/token','iat'=>time(),'exp'=>time()+3600]));
    if(!openssl_sign($unsigned,$signature,$credentials['private_key'],OPENSSL_ALGO_SHA256)) throw new RuntimeException('Không ký được yêu cầu Google.');
    $response=paygoogle_http('https://oauth2.googleapis.com/token','POST',['Content-Type: application/x-www-form-urlencoded'],http_build_query(['grant_type'=>'urn:ietf:params:oauth:grant-type:jwt-bearer','assertion'=>$unsigned.'.'.$base($signature)]));
    if(empty($response['access_token'])) throw new RuntimeException('Google không cấp quyền truy cập.'); return $token=$response['access_token'];
}
function paygoogle_request(array $config,string $suffix,string $method='GET',?array $body=null): array {
    return paygoogle_http('https://sheets.googleapis.com/v4/spreadsheets/'.rawurlencode($config['spreadsheetId']).$suffix,$method,['Authorization: Bearer '.paygoogle_token(),'Content-Type: application/json'],$body===null?null:paypub_json($body));
}
function paygoogle_tab(array $config): string { return "'".str_replace("'","''",$config['tab'])."'"; }
function paygoogle_rows(array $config): array {
    $result=paygoogle_request($config,'/values/'.rawurlencode(paygoogle_tab($config).'!A1:ZZ5000').'?valueRenderOption=UNFORMATTED_VALUE');
    return $result['values'] ?? [];
}
function paygoogle_receipt_rows(array $config,?callable $send=null): array {
    if(empty($config['columns']['receipt'])) throw new InvalidArgumentException('Hãy lưu cấu hình cột Ký nhận trong phần Đồng bộ Sheet trước.');
    $column=$config['columns']['receipt']; $index=paypub_col($column); $request=$send ?? 'paygoogle_request';
    $result=$request($config,'/values/'.rawurlencode(paygoogle_tab($config).'!A1:ZZ5000').'?valueRenderOption=UNFORMATTED_VALUE');
    $rows=$result['values'] ?? [];
    $formulas=$request($config,'/values/'.rawurlencode(paygoogle_tab($config).'!'.$column.'1:'.$column.'5000').'?valueRenderOption=FORMULA');
    foreach($rows as $i=>&$row) $row[$index]=$formulas['values'][$i][0] ?? ''; unset($row);
    return $rows;
}
function paygoogle_write_hours(array $config,array $plan,?callable $send=null): void {
    $data=[]; foreach($plan as $item) if($item['status']==='ready') foreach(['hours','weekend'] as $key) $data[]=['range'=>paygoogle_tab($config).'!'.$config['columns'][$key].$item['row'],'values'=>[[$item[$key]]]];
    if($data) ($send ?? 'paygoogle_request')($config,'/values:batchUpdate','POST',['valueInputOption'=>'RAW','data'=>$data]);
}
function paygoogle_write_receipt(array $config,array $entries,array $rows,string $entryId,bool $checked,?callable $send=null): array {
    $selected=null;
    foreach(paypub_receipts($entries,$rows,$config) as $item) if($item['entryId']===$entryId) $selected=$item;
    if(!$selected || !$selected['editable']) throw new InvalidArgumentException($selected['message'] ?? 'Không tìm thấy nhân viên theo giờ trong đợt lương.');
    ($send ?? 'paygoogle_request')($config,'/values:batchUpdate','POST',['valueInputOption'=>'RAW','data'=>[
        ['range'=>paygoogle_tab($config).'!'.$config['columns']['receipt'].$selected['row'],'values'=>[[$checked?'x':'']]]
    ]]);
    return array_replace($selected,['checked'=>$checked]);
}
function paygoogle_new_row(array $config,array $item,int $template,int $target,array $rows): void {
    if($template<2 || $target<2 || $template===$target || empty($rows[$template-1]) || array_filter($rows[$target-1] ?? [],fn($v)=>$v!=='' && $v!==null)) throw new InvalidArgumentException('Chọn dòng mẫu có dữ liệu và dòng đích trống, khác dòng mẫu.');
    // Read formulas as well: a formula returning an empty string is not an empty target.
    $targetData=paygoogle_request($config,'/values/'.rawurlencode(paygoogle_tab($config).'!A'.$target.':ZZ'.$target).'?valueRenderOption=FORMULA');
    if(array_filter($targetData['values'][0] ?? [],fn($v)=>$v!=='' && $v!==null)) throw new InvalidArgumentException('Dòng đích có dữ liệu hoặc công thức.');
    $meta=paygoogle_request($config,'?fields=sheets.properties'); $sheet=null;
    foreach($meta['sheets'] ?? [] as $candidate) if($candidate['properties']['title']===$config['tab']) $sheet=$candidate['properties'];
    if(!$sheet || $target>(int)$sheet['gridProperties']['rowCount']) throw new InvalidArgumentException('Dòng đích nằm ngoài tab. Hãy thêm dòng trống trong Sheet trước.');
    $id=$sheet['sheetId'];
    // Copy formulas across the template, including intermediate base-pay columns.
    // Literal values (personal amounts, names, advances) are never copied.
    $requests=[['copyPaste'=>['source'=>['sheetId'=>$id,'startRowIndex'=>$template-1,'endRowIndex'=>$template,'startColumnIndex'=>0,'endColumnIndex'=>min(702,(int)$sheet['gridProperties']['columnCount'])],'destination'=>['sheetId'=>$id,'startRowIndex'=>$target-1,'endRowIndex'=>$target,'startColumnIndex'=>0,'endColumnIndex'=>min(702,(int)$sheet['gridProperties']['columnCount'])],'pasteType'=>'PASTE_FORMULA']]];
    // Never inherit a personal advance from the template's net formula.
    $values=['code'=>$item['key'],'name'=>$item['name'],'role'=>$item['role'],'hours'=>$item['hours'],'weekend'=>$item['weekend']];
    foreach($values as $key=>$value) $requests[]=['updateCells'=>['start'=>['sheetId'=>$id,'rowIndex'=>$target-1,'columnIndex'=>paypub_col($config['columns'][$key])],'rows'=>[['values'=>[['userEnteredValue'=>is_numeric($value) && in_array($key,['hours','weekend'],true)?['numberValue'=>(float)$value]:['stringValue'=>(string)$value]]]]],'fields'=>'userEnteredValue']];
    $requests[]=['updateCells'=>['start'=>['sheetId'=>$id,'rowIndex'=>$target-1,'columnIndex'=>paypub_col($config['columns']['net'])],'rows'=>[['values'=>[['userEnteredValue'=>['formulaValue'=>'='.$config['columns']['total'].$target]]]]],'fields'=>'userEnteredValue']];
    paygoogle_request($config,':batchUpdate','POST',['requests'=>$requests]);
}
