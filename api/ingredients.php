<?php

declare(strict_types=1);
require_once __DIR__ . '/_lib/search.php';

require_once __DIR__ . '/_lib/bootstrap.php';
require_once __DIR__ . '/_lib/auth.php';
require_once __DIR__ . '/_lib/field_inventory.php';
require_once __DIR__ . '/_lib/ingredients.php';
require_once __DIR__ . '/_lib/inventory_issues_schema.php';
require_once __DIR__ . '/_lib/products_inventory.php';
require_once __DIR__ . '/_lib/inventory_stock_timeline.php';

inventory_issues_ensure_schema();

function ingredient_component_rows(string $ingredientId): array
{
    $statement = db()->prepare('SELECT ic.component_ingredient_id,ic.input_quantity,
        source.ingredient_code,source.ingredient_name,COALESCE(NULLIF(source.base_unit,""),source.unit) unit,source.cost
        FROM ingredient_components ic JOIN ingredients source ON source.id=ic.component_ingredient_id
        WHERE ic.parent_ingredient_id=:parent ORDER BY source.ingredient_name');
    $statement->execute(['parent'=>$ingredientId]);
    return array_map(static fn(array $row):array=>[
        'ingredientId'=>(string)$row['component_ingredient_id'],'ingredientCode'=>(string)$row['ingredient_code'],
        'ingredientName'=>(string)$row['ingredient_name'],'unit'=>(string)($row['unit']??''),
        'inputQuantity'=>(float)$row['input_quantity'],'cost'=>$row['cost']!==null?(float)$row['cost']:null,
    ],$statement->fetchAll());
}

function ingredient_replace_components(string $parentId, array $components): void
{
    db()->prepare('DELETE FROM ingredient_components WHERE parent_ingredient_id=:parent')->execute(['parent'=>$parentId]);
    if($components===[])return;
    $insert=db()->prepare('INSERT INTO ingredient_components(parent_ingredient_id,component_ingredient_id,input_quantity) VALUES(:parent,:component,:quantity)');
    foreach($components as$component)$insert->execute(['parent'=>$parentId,'component'=>$component['ingredientId'],'quantity'=>$component['inputQuantity']]);
}

function ingredient_payload(array $row): array
{
    $components=ingredient_component_rows((string)$row['id']);
    $output=$row['conversion_output_quantity']!==null?(float)$row['conversion_output_quantity']:null;
    $componentCost=$components!==[]&&$output&&$output>0?array_reduce($components,static fn(float$sum,array$item):float=>$sum+(float)($item['cost']??0)*(float)$item['inputQuantity'],0.0)/$output:null;
    return [
        'id' => (string) $row['id'],
        'ingredientCode' => (string) $row['ingredient_code'],
        'ingredientName' => (string) $row['ingredient_name'],
        'unit' => $row['base_unit'] ?: ($row['unit'] ?: ''),
        'purchaseUnit' => $row['purchase_unit'] ?: ($row['unit'] ?: ''),
        'baseUnit' => $row['base_unit'] ?: ($row['unit'] ?: ''),
        'purchaseToBaseFactor' => max(0.000001, (float) ($row['purchase_to_base_factor'] ?? 1)),
        'cost' => $componentCost!==null?round($componentCost,6):(($row['effective_cost'] ?? $row['cost']) !== null ? (float) ($row['effective_cost'] ?? $row['cost']) : null),
        'directCost' => $row['cost'] !== null ? (float) $row['cost'] : null,
        'conversionSourceIngredientId' => $row['conversion_source_ingredient_id'] ?: null,
        'conversionSourceCode' => $row['conversion_source_code'] ?? null,
        'conversionSourceName' => $row['conversion_source_name'] ?? null,
        'conversionSourceUnit' => $row['conversion_source_unit'] ?? null,
        'conversionInputQuantity' => $row['conversion_input_quantity'] !== null ? (float) $row['conversion_input_quantity'] : null,
        'conversionOutputQuantity' => $row['conversion_output_quantity'] !== null ? (float) $row['conversion_output_quantity'] : null,
        'conversionComponents' => $components,
        'stockQuantity' => (float) $row['stock_quantity'],
        'preparationStockQuantity' => (string) $row['store_id'] === 'warehouse'
            ? 0.0
            : (float) ($row['preparation_stock_quantity'] ?? 0),
        'itemKind' => in_array(($row['item_kind'] ?? 'ingredient'), ['ingredient', 'consumable', 'fresh'], true)
            ? (string) $row['item_kind'] : 'ingredient',
        'periodReceivedAmount' => (float) ($row['period_received_amount'] ?? 0),
        'periodReceivedQuantity' => (float) ($row['period_received_quantity'] ?? 0),
        'periodIssuedQuantity' => (float) ($row['period_issued_quantity'] ?? 0),
        'supplierId' => $row['supplier_id'] ?: null,
        'supplierCode' => $row['supplier_code'] ?? null,
        'supplierName' => $row['supplier_name'] ?? null,
        'supplierItemCode' => $row['supplier_item_code'] ?: '',
        'description' => $row['description'] ?: '',
        'isActive' => (bool) $row['is_active'],
        'storeId' => (string) $row['store_id'],
    ];
}

function ingredient_conversion_values(string $storeId, array $body, ?array $existing = null): array
{
    $rawComponents=array_key_exists('conversionComponents',$body)&&is_array($body['conversionComponents'])?$body['conversionComponents']:($existing?ingredient_component_rows((string)$existing['id']):[]);
    $output = is_numeric($body['conversionOutputQuantity'] ?? ($existing['conversion_output_quantity'] ?? null))
        ? (float) ($body['conversionOutputQuantity'] ?? $existing['conversion_output_quantity']) : null;
    $cost = is_numeric($body['cost'] ?? ($existing['cost'] ?? null))
        ? (float) ($body['cost'] ?? $existing['cost']) : null;

    if ($rawComponents === []) {
        return ['source' => null, 'input' => null, 'output' => null, 'cost' => $cost, 'components'=>[]];
    }
    if (!$output || $output <= 0) {
        respond_error('Quy đổi bán thành phẩm không hợp lệ.', 422);
    }
    $statement = db()->prepare(
        'SELECT i.id,i.cost,i.conversion_source_ingredient_id,
          (SELECT COUNT(*) FROM ingredient_components nested WHERE nested.parent_ingredient_id=i.id) component_count
         FROM ingredients i WHERE i.id=:id AND i.store_id=:store_id AND i.is_active=1 LIMIT 1'
    );
    $components=[];$seen=[];$totalCost=0.0;
    foreach($rawComponents as$item){$sourceId=trim((string)($item['ingredientId']??$item['componentIngredientId']??''));$input=is_numeric($item['inputQuantity']??null)?round((float)$item['inputQuantity'],6):0.0;
        if($sourceId===''||$input<=0||isset($seen[$sourceId])||($existing&&$sourceId===(string)$existing['id']))respond_error('Thành phần bán thành phẩm không hợp lệ hoặc bị trùng.',422);
        $statement->execute(['id'=>$sourceId,'store_id'=>$storeId]);$source=$statement->fetch();$statement->closeCursor();
        if(!$source||!empty($source['conversion_source_ingredient_id'])||(int)$source['component_count']>0)respond_error('Thành phần phải là nguyên liệu gốc đang hoạt động.',422);
        $seen[$sourceId]=true;$components[]=['ingredientId'=>$sourceId,'inputQuantity'=>$input];$totalCost+=(float)($source['cost']??0)*$input;
    }
    $first=$components[0];
    return ['source'=>$first['ingredientId'],'input'=>$first['inputQuantity'],'output'=>round($output,6),'cost'=>round($totalCost/$output,6),'components'=>$components];
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'GET') {
    $user = auth_require_permission([
        'ingredients.access',
        'products.components.update',
        'inventory_stock.view',
        'product.access',
        'inventory_checks.access',
        'inventory_issues.access',
        'inventory_receipts.access',
        'inventory_receipts.view',
    ]);
    $storeId = trim((string) ($_GET['areaId'] ?? $_GET['storeId'] ?? ''));
    field_inventory_require_store($user, $storeId);
    if (strtolower(trim((string) ($_GET['action'] ?? ''))) === 'next-code') {
        $prefix = $storeId === 'warehouse' ? 'VT' : 'NL';
        respond_ok(['suggestedCode' => ingredients_next_code($prefix, 'ingredients', 'ingredient_code')]);
    }
    $search = trim((string) ($_GET['search'] ?? ''));
    $stockContext = strtolower(trim((string) ($_GET['context'] ?? ''))) === 'stock';
    $stockDate=null;
    if($stockContext && isset($_GET['stockDate'])) {
        try { $stockDate=inventory_stock_date((string)$_GET['stockDate']); }
        catch(InvalidArgumentException $e) { respond_error($e->getMessage(),422); }
        products_inventory_ensure_schema();
    }
    $dateFrom = trim((string) ($_GET['dateFrom'] ?? date('Y-m-01')));
    $dateTo = trim((string) ($_GET['dateTo'] ?? date('Y-m-t')));
    $fromDate = DateTimeImmutable::createFromFormat('!Y-m-d', $dateFrom);
    $toDate = DateTimeImmutable::createFromFormat('!Y-m-d', $dateTo);
    if (!$fromDate || $fromDate->format('Y-m-d') !== $dateFrom || !$toDate || $toDate->format('Y-m-d') !== $dateTo || $dateFrom > $dateTo) {
        respond_error('Khoảng thời gian không hợp lệ.', 422);
    }
    $params = ['store_id' => $storeId, 'date_from_receipt' => $dateFrom, 'date_to_receipt' => $dateTo, 'date_from_issue' => $dateFrom, 'date_to_issue' => $dateTo];
    $sql = 'SELECT i.*,s.supplier_code,s.supplier_name,
                   COALESCE(received.total,0) AS period_received_quantity,
                   COALESCE(received.amount,0) AS period_received_amount,
                   COALESCE(issued.total,0) AS period_issued_quantity,
                   source.ingredient_code AS conversion_source_code,
                   source.ingredient_name AS conversion_source_name,
                   COALESCE(NULLIF(source.base_unit,""),source.unit) AS conversion_source_unit,
                   source.cost AS conversion_source_cost,
                   CASE
                     WHEN source.id IS NOT NULL AND i.conversion_input_quantity>0 AND i.conversion_output_quantity>0
                     THEN source.cost*i.conversion_input_quantity/i.conversion_output_quantity
                     ELSE i.cost
                   END AS effective_cost
            FROM ingredients i
            LEFT JOIN suppliers s
              ON s.id COLLATE utf8mb4_unicode_ci=i.supplier_id COLLATE utf8mb4_unicode_ci
            LEFT JOIN ingredients source
              ON source.id COLLATE utf8mb4_unicode_ci=i.conversion_source_ingredient_id COLLATE utf8mb4_unicode_ci
            LEFT JOIN (
              SELECT rii.ingredient_id,SUM(rii.quantity) total,SUM(rii.line_total) amount
              FROM inventory_receipt_items rii JOIN inventory_receipts ir ON ir.id=rii.receipt_id
              WHERE ir.status="completed" AND ir.receipt_date BETWEEN :date_from_receipt AND :date_to_receipt
              GROUP BY rii.ingredient_id
            ) received ON received.ingredient_id=i.id
            LEFT JOIN (
              SELECT iii.ingredient_id,SUM(iii.quantity) total
              FROM inventory_issue_items iii JOIN inventory_issues ii ON ii.id=iii.issue_id
              WHERE ii.status="completed" AND ii.issue_date BETWEEN :date_from_issue AND :date_to_issue
              GROUP BY iii.ingredient_id
            ) issued ON issued.ingredient_id=i.id
            WHERE i.store_id=:store_id';
    if ($stockContext) {
        $sql .= ' AND COALESCE(i.item_kind,"ingredient")<>"fresh"';
    }
    if ($search !== '') {
        $sql .= ' AND (' . admin_search_expression('i.ingredient_code') . ' LIKE :needle_code OR ' . admin_search_expression('i.ingredient_name') . ' LIKE :needle_name
                       OR ' . admin_search_expression('i.normalized_name') . ' LIKE :normalized OR ' . admin_search_expression('s.supplier_name') . ' LIKE :needle_supplier)';
        $needle = admin_search_value($search);
        $params['needle_code'] = $needle;
        $params['needle_name'] = $needle;
        $params['needle_supplier'] = $needle;
        $params['normalized'] = '%' . ingredients_normalized_name($search) . '%';
    }
    $sql .= ' ORDER BY i.ingredient_name';
    $statement = db()->prepare($sql);
    if($stockDate!==null) db()->beginTransaction();
    $statement->execute($params);
    $items = array_map('ingredient_payload', $statement->fetchAll());
    if($stockDate!==null) {
        $events=inventory_stock_events(db(),$storeId);
        foreach($items as &$item) $item['stockQuantity']=inventory_timeline_quantity((float)$item['stockQuantity'],$events[$item['id']] ?? [],$stockDate);
        unset($item);
        db()->commit();
    }
    if ($stockContext && ($user['role'] ?? '') !== 'admin') {
        foreach ($items as &$item) {
            $item['cost'] = null;
            $item['directCost'] = null;
            $item['periodReceivedAmount'] = null;
            foreach ($item['conversionComponents'] as &$component) $component['cost'] = null;
            unset($component);
        }
        unset($item);
    }
    respond_ok([
        'items' => $items,
        'period' => ['dateFrom' => $dateFrom, 'dateTo' => $dateTo],
        'canCreate' => field_inventory_has_permission($user, 'products.create'),
        'suggestedCode' => ingredients_next_code($storeId === 'warehouse' ? 'VT' : 'NL', 'ingredients', 'ingredient_code'),
    ]);
}

$body = read_json_body();
$bodyAction = strtolower(trim((string) ($body['action'] ?? '')));
$user = auth_require_permission($bodyAction === 'migrate-category'
    ? ['ingredients.access', 'product.access', 'inventory_checks.access', 'inventory_issues.access', 'inventory_receipts.access', 'inventory_receipts.view']
    : ['ingredients.access', 'product.access', 'products.create', 'inventory_receipts.access', 'inventory_receipts.update']);
$storeId = trim((string) ($body['areaId'] ?? $body['storeId'] ?? $_GET['storeId'] ?? ''));
field_inventory_require_store($user, $storeId);

if ($method === 'POST') {
    if ($bodyAction === 'reset-stock') {
        require_once __DIR__ . '/_lib/reset_ingredient_stock.php';
        try {
            $updatedCount = reset_ingredient_stock(db(), $user, $storeId);
            respond_ok(['updatedCount'=>$updatedCount, 'storeId'=>$storeId]);
        } catch (DomainException $exception) {
            respond_error($exception->getMessage(), $exception->getCode());
        }
    }

    if ($bodyAction === 'migrate-category') {
        $statement = db()->prepare(
            'INSERT INTO ingredients (
                id,store_id,ingredient_code,ingredient_name,normalized_name,unit,purchase_unit,base_unit,
                purchase_to_base_factor,cost,stock_quantity,supplier_id,supplier_item_code,description,is_active
             )
             SELECT UUID(),p.store_id,p.product_code,p.product_name,p.normalized_name,
                COALESCE(NULLIF(p.unit,""),"đơn vị"),COALESCE(NULLIF(p.unit,""),"đơn vị"),
                COALESCE(NULLIF(p.unit,""),"đơn vị"),1,p.cost,p.stock_quantity,NULL,NULL,p.description,p.is_selling
             FROM products p
             INNER JOIN categories c ON c.id COLLATE utf8mb4_unicode_ci=p.category_id COLLATE utf8mb4_unicode_ci
             WHERE p.store_id=:store_id AND LOWER(c.name)=LOWER(:category_name)
               AND NOT EXISTS (
                 SELECT 1 FROM ingredients i
                 WHERE i.store_id=p.store_id AND LOWER(i.ingredient_code)=LOWER(p.product_code)
               )'
        );
        $statement->execute(['store_id' => $storeId, 'category_name' => 'Nguyên liệu']);
        $migratedCount = $statement->rowCount();
        $markMoved = db()->prepare(
            'UPDATE products p
             INNER JOIN categories c ON c.id COLLATE utf8mb4_unicode_ci=p.category_id COLLATE utf8mb4_unicode_ci
             SET p.item_type="ingredient",p.is_selling=0
             WHERE p.store_id=:store_id AND LOWER(c.name)=LOWER(:category_name)'
        );
        $markMoved->execute(['store_id' => $storeId, 'category_name' => 'Nguyên liệu']);
        respond_ok(['migratedCount' => $migratedCount, 'movedCount' => $markMoved->rowCount()]);
    }
    $code = trim((string) ($body['ingredientCode'] ?? $body['productCode'] ?? ''));
    $name = trim((string) ($body['ingredientName'] ?? $body['productName'] ?? ''));
    $purchaseUnit = trim((string) ($body['purchaseUnit'] ?? $body['unit'] ?? ''));
    $baseUnit = trim((string) ($body['baseUnit'] ?? $body['unit'] ?? ''));
    $conversionFactor = is_numeric($body['purchaseToBaseFactor'] ?? null) ? (float) $body['purchaseToBaseFactor'] : 1.0;
    $itemKind = strtolower(trim((string) ($body['itemKind'] ?? 'ingredient')));
    if (!in_array($itemKind, ['ingredient', 'consumable', 'fresh'], true)) respond_error('Loại nguyên vật liệu không hợp lệ.', 422);
    if ($name === '') {
        respond_error('Vui lòng nhập tên nguyên liệu.', 422);
    }
    if ($purchaseUnit === '' || $baseUnit === '' || $conversionFactor <= 0) {
        respond_error('Vui lòng nhập đơn vị nhập, đơn vị sử dụng và hệ số quy đổi lớn hơn 0.', 422);
    }
    $supplierId = trim((string) ($body['supplierId'] ?? '')) ?: null;
    if ($supplierId) {
        $supplier = db()->prepare('SELECT 1 FROM suppliers WHERE id=:id AND store_id=:store_id LIMIT 1');
        $supplier->execute(['id' => $supplierId, 'store_id' => $storeId]);
        if (!$supplier->fetchColumn()) respond_error('Nhà phân phối không thuộc khu vực này.', 422);
    }
    $conversion = ingredient_conversion_values($storeId, $body);
    $id = uuidv4();
    $pdo = db();
    $lock = $pdo->query("SELECT GET_LOCK('tn_company_ingredient_code_create', 10)")->fetchColumn();
    if ((int) $lock !== 1) {
        respond_error('Hệ thống đang cấp mã nguyên liệu. Vui lòng thử lại.', 503);
    }
    try {
        if ($code === '') {
            $code = ingredients_next_code($storeId === 'warehouse' ? 'VT' : 'NL', 'ingredients', 'ingredient_code');
        }
        $duplicate = $pdo->prepare(
            'SELECT id FROM ingredients
             WHERE store_id=:store_id AND
               (LOWER(ingredient_code)=LOWER(:code) OR normalized_name=:normalized) LIMIT 1'
        );
        $duplicate->execute([
            'store_id' => $storeId, 'code' => $code, 'normalized' => ingredients_normalized_name($name),
        ]);
        if ($duplicate->fetchColumn()) {
            $pdo->query("SELECT RELEASE_LOCK('tn_company_ingredient_code_create')");
            respond_error('Mã hoặc tên nguyên liệu đã tồn tại trong khu vực.', 409);
        }
        $pdo->beginTransaction();
        $statement = $pdo->prepare(
            'INSERT INTO ingredients
             (id,store_id,ingredient_code,ingredient_name,normalized_name,unit,purchase_unit,base_unit,purchase_to_base_factor,
              conversion_source_ingredient_id,conversion_input_quantity,conversion_output_quantity,cost,stock_quantity,
              supplier_id,supplier_item_code,description,is_active,item_kind)
             VALUES
             (:id,:store_id,:code,:name,:normalized,:unit,:purchase_unit,:base_unit,:conversion_factor,
              :conversion_source,:conversion_input,:conversion_output,:cost,:stock,:supplier,:supplier_item_code,:description,:active,:item_kind)'
        );
        $statement->execute([
            'id' => $id, 'store_id' => $storeId, 'code' => $code, 'name' => $name,
            'normalized' => ingredients_normalized_name($name),
            'unit' => $baseUnit,
            'purchase_unit' => $purchaseUnit,
            'base_unit' => $baseUnit,
            'conversion_factor' => round($conversionFactor, 6),
            'conversion_source' => $conversion['source'],
            'conversion_input' => $conversion['input'],
            'conversion_output' => $conversion['output'],
            'cost' => $conversion['cost'],
            'stock' => is_numeric($body['stockQuantity'] ?? null) ? round((float) $body['stockQuantity'], 3) : 0,
            'supplier' => $supplierId,
            'supplier_item_code' => trim((string) ($body['supplierItemCode'] ?? '')) ?: null,
            'description' => trim((string) ($body['description'] ?? '')) ?: null,
            'active' => array_key_exists('isActive', $body) && !$body['isActive'] ? 0 : 1,
            'item_kind' => $itemKind,
        ]);
        ingredient_replace_components($id,$conversion['components']);
        $created = ingredients_find($storeId, $id);
        if (!$created) {
            throw new RuntimeException('Khong the doc lai nguyen lieu vua tao.');
        }
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    } finally {
        $pdo->query("SELECT RELEASE_LOCK('tn_company_ingredient_code_create')");
    }
    respond_ok(['created' => true, 'item' => ingredient_payload($created)], 201);
}

$code = trim((string) ($body['ingredientCode'] ?? $_GET['ingredientCode'] ?? ''));
$existing = ingredients_find($storeId, $code);
if (!$existing) respond_error('Không tìm thấy nguyên liệu.', 404);

if ($method === 'PATCH' && $bodyAction === 'restore') {
    db()->prepare('UPDATE ingredients SET is_active=1,updated_at=NOW() WHERE id=:id')
        ->execute(['id' => $existing['id']]);
    respond_ok(['restored' => true]);
}

if (in_array($method, ['PUT', 'PATCH'], true)) {
    $name = trim((string) ($body['ingredientName'] ?? $existing['ingredient_name']));
    $purchaseUnit = trim((string) ($body['purchaseUnit'] ?? $existing['purchase_unit'] ?? $existing['unit'] ?? ''));
    $baseUnit = trim((string) ($body['baseUnit'] ?? $existing['base_unit'] ?? $existing['unit'] ?? ''));
    $conversionFactor = is_numeric($body['purchaseToBaseFactor'] ?? $existing['purchase_to_base_factor'] ?? 1)
        ? (float) ($body['purchaseToBaseFactor'] ?? $existing['purchase_to_base_factor'] ?? 1) : 1.0;
    $itemKind = strtolower(trim((string) ($body['itemKind'] ?? $existing['item_kind'] ?? 'ingredient')));
    if (!in_array($itemKind, ['ingredient', 'consumable', 'fresh'], true)) respond_error('Loại nguyên vật liệu không hợp lệ.', 422);
    if ($purchaseUnit === '' || $baseUnit === '' || $conversionFactor <= 0) {
        respond_error('Quy cách nguyên liệu không hợp lệ.', 422);
    }
    $supplierId = array_key_exists('supplierId', $body)
        ? (trim((string) $body['supplierId']) ?: null)
        : ($existing['supplier_id'] ?: null);
    $conversion = ingredient_conversion_values($storeId, $body, $existing);
    $statement = db()->prepare(
        'UPDATE ingredients SET ingredient_name=:name,normalized_name=:normalized,unit=:unit,purchase_unit=:purchase_unit,
          base_unit=:base_unit,purchase_to_base_factor=:conversion_factor,
          conversion_source_ingredient_id=:conversion_source,conversion_input_quantity=:conversion_input,
          conversion_output_quantity=:conversion_output,cost=:cost,
          stock_quantity=:stock,supplier_id=:supplier,supplier_item_code=:supplier_item_code,
          description=:description,is_active=:active,item_kind=:item_kind,updated_at=NOW()
         WHERE id=:id'
    );
    $statement->execute([
        'id' => $existing['id'], 'name' => $name, 'normalized' => ingredients_normalized_name($name),
        'unit' => $baseUnit,
        'purchase_unit' => $purchaseUnit,
        'base_unit' => $baseUnit,
        'conversion_factor' => round($conversionFactor, 6),
        'conversion_source' => $conversion['source'],
        'conversion_input' => $conversion['input'],
        'conversion_output' => $conversion['output'],
        'cost' => $conversion['cost'],
        'stock' => is_numeric($body['stockQuantity'] ?? $existing['stock_quantity'])
            ? round((float) ($body['stockQuantity'] ?? $existing['stock_quantity']), 3) : 0,
        'supplier' => $supplierId,
        'supplier_item_code' => trim((string) ($body['supplierItemCode'] ?? $existing['supplier_item_code'])) ?: null,
        'description' => trim((string) ($body['description'] ?? $existing['description'])) ?: null,
        'active' => array_key_exists('isActive', $body) ? ($body['isActive'] ? 1 : 0) : (int) $existing['is_active'],
        'item_kind' => $itemKind,
    ]);
    ingredient_replace_components((string)$existing['id'],$conversion['components']);
    respond_ok(['updated' => true, 'item' => ingredient_payload(ingredients_find($storeId, (string) $existing['id']) ?: $existing)]);
}

if ($method === 'DELETE') {
    $mode = strtolower(trim((string) ($_GET['mode'] ?? 'hide')));
    if ($mode !== 'hard') {
        db()->prepare('UPDATE ingredients SET is_active=0,updated_at=NOW() WHERE id=:id')->execute(['id' => $existing['id']]);
        respond_ok(['deleted' => false, 'deactivated' => true]);
    }
    $used = db()->prepare(
        'SELECT (SELECT COUNT(*) FROM product_ingredients WHERE ingredient_id=:product_ingredient_id)
              + (SELECT COUNT(*) FROM ingredients WHERE conversion_source_ingredient_id=:conversion_source_id)
              + (SELECT COUNT(*) FROM ingredient_components WHERE component_ingredient_id=:component_id OR parent_ingredient_id=:parent_id)
              + (SELECT COUNT(*) FROM inventory_receipt_items WHERE ingredient_id=:receipt_ingredient_id OR product_id=:receipt_product_id)
              + (SELECT COUNT(*) FROM inventory_issue_items WHERE ingredient_id=:issue_ingredient_id)'
    );
    $used->execute([
        'product_ingredient_id' => $existing['id'], 'conversion_source_id' => $existing['id'],
        'component_id' => $existing['id'], 'parent_id' => $existing['id'],
        'receipt_ingredient_id' => $existing['id'], 'receipt_product_id' => $existing['id'],
        'issue_ingredient_id' => $existing['id'],
    ]);
    if ((int) $used->fetchColumn() > 0) {
        respond_error('Nguyen lieu da co lich su su dung. Hay dung Tam an de giu chung tu cu.', 409);
    }
    db()->prepare('DELETE FROM ingredients WHERE id=:id')->execute(['id' => $existing['id']]);
    respond_ok(['deleted' => true, 'deactivated' => false]);
}

respond_error('Method not allowed', 405);
