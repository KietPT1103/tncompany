<?php
declare(strict_types=1);

// Run the endpoint's actual JOIN queries with deliberately mixed table collations.
// Only connection-local temporary tables are written; no application data is used.
$queries=[];
foreach(['payroll-publication.php','payroll-lookup.php'] as $file) {
    $source=file_get_contents(__DIR__.'/../public/api/'.$file);
    preg_match_all("/'(SELECT [^']*JOIN payrolls[^']*)'/",$source,$matches);
    foreach($matches[1] as $sql) $queries[]=$sql;
}
if(count($queries)!==3) throw new RuntimeException('Expected three publication/lookup JOIN queries.');
foreach($queries as $sql) {
    if(!str_contains($sql,'p.id COLLATE utf8mb4_unicode_ci=pp.payroll_id COLLATE utf8mb4_unicode_ci')) throw new RuntimeException('Publication JOIN must explicitly handle mixed collations.');
    if(str_contains($sql,'JOIN stores') && !str_contains($sql,'s.id COLLATE utf8mb4_unicode_ci=p.store_id COLLATE utf8mb4_unicode_ci')) throw new RuntimeException('Store JOIN must explicitly handle mixed collations.');
}
try {
    $pdo=new PDO(getenv('PAYROLL_TEST_MYSQL_DSN') ?: 'mysql:host=127.0.0.1;port=3306;dbname=mysql',getenv('PAYROLL_TEST_MYSQL_USER') ?: 'root',getenv('PAYROLL_TEST_MYSQL_PASSWORD') ?: '',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
} catch(PDOException $e) { echo "PASS JOIN collation guards; SKIP MySQL integration (local test server unavailable)\n"; exit; }
$pdo->exec('CREATE TEMPORARY TABLE payroll_publications (payroll_id VARCHAR(36), config_json TEXT, snapshot_json TEXT, published_at DATETIME) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci');
$pdo->exec('CREATE TEMPORARY TABLE payrolls (id VARCHAR(36), store_id VARCHAR(50)) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$pdo->exec('CREATE TEMPORARY TABLE stores (id VARCHAR(50), name VARCHAR(100)) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci');
$pdo->exec("INSERT INTO payrolls VALUES ('p1','cafe')");
$pdo->exec("INSERT INTO stores VALUES ('cafe','Cafe')");
$pdo->exec("INSERT INTO payroll_publications VALUES ('p1','{}','{}',NOW())");
foreach($queries as $sql) {
    $statement=$pdo->prepare($sql);
    $statement->execute(str_contains($sql,'<>?')?['farm']:(str_contains($sql,'payroll_id=?')?['p1','cafe']:[]));
    if(count($statement->fetchAll())!==1) throw new RuntimeException('Mixed-collation query must return the published payroll.');
}
echo "PASS three actual JOIN queries with mixed MySQL collations\n";
