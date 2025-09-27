<?php declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Ripple\Database\PDO as RipplePDO;

$dsn = "mysql:host=127.0.0.1;port=3306;dbname=test_db;charset=utf8mb4";
$pdo = new RipplePDO($dsn, 'root', '123456');

$pdo->exec("CREATE TABLE IF NOT EXISTS data_types (
    id INT AUTO_INCREMENT PRIMARY KEY,
    int_col INT,
    float_col FLOAT,
    decimal_col DECIMAL(10,2),
    varchar_col VARCHAR(255),
    text_col TEXT,
    json_col JSON,
    bool_col BOOLEAN,
    date_col DATE,
    datetime_col DATETIME,
    timestamp_col TIMESTAMP DEFAULT CURRENT_TIMESTAMP
)");

$stmt = $pdo->prepare("INSERT INTO data_types 
    (int_col, float_col, decimal_col, varchar_col, text_col, json_col, bool_col, date_col, datetime_col) 
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");

$stmt->execute([
    42,
    3.14159,
    '123.45',
    'Hello World',
    'This is a long text content',
    \json_encode(['key' => 'value', 'number' => 123]),
    1,
    '2024-01-15',
    '2024-01-15 14:30:00'
]);

$result = $pdo->query("SELECT * FROM data_types WHERE id = 1")->fetch();
echo "Int: {$result['int_col']}\n";
echo "Float: {$result['float_col']}\n";
echo "Decimal: {$result['decimal_col']}\n";
echo "Varchar: {$result['varchar_col']}\n";
echo "JSON: {$result['json_col']}\n";
echo "Boolean: " . ($result['bool_col'] ? 'true' : 'false') . "\n";
echo "Date: {$result['date_col']}\n";
echo "DateTime: {$result['datetime_col']}\n";
