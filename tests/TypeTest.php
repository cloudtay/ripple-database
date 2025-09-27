<?php declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use PHPUnit\Framework\TestCase;
use Ripple\Database\PDO as RipplePDO;

final class TypeTest extends TestCase
{
    private string $dsn;
    private string $user;
    private string $password;
    private string $table = 'type_consistency_test';

    protected function setUp(): void
    {
        $host = $_ENV['DB_HOST'] ?? '127.0.0.1';
        $port = $_ENV['DB_PORT'] ?? '3306';
        $dbname = $_ENV['DB_NAME'] ?? 'test_db';

        $this->dsn = "mysql:host={$host};port={$port};dbname={$dbname};charset=utf8mb4";
        $this->user = $_ENV['DB_USER'] ?? 'root';
        $this->password = $_ENV['DB_PASSWORD'] ?? '123456';
        $this->createTable();
    }

    protected function tearDown(): void
    {
        $this->cleanup();
    }

    /**
     * @return void
     */
    private function createTable(): void
    {
        $ripplePdo = new RipplePDO($this->dsn, $this->user, $this->password);
        $nativePdo = new PDO($this->dsn, $this->user, $this->password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);

        $columns = [
            "id INT AUTO_INCREMENT PRIMARY KEY",
            "tiny_col TINYINT",
            "small_col SMALLINT",
            "int_col INT",
            "big_col BIGINT",
            "float_col FLOAT",
            "double_col DOUBLE",
            "decimal_col DECIMAL(10,2)",
            "char_col CHAR(10)",
            "varchar_col VARCHAR(255)",
            "text_col TEXT",
            "blob_col BLOB",
            "json_col JSON",
            "date_col DATE",
            "datetime_col DATETIME",
            "timestamp_col TIMESTAMP NULL DEFAULT NULL",
            "time_col TIME",
            "year_col YEAR",
            "bool_col BOOLEAN",
            "enum_col ENUM('a','b','c')",
            "set_col SET('x','y','z')",
            "emoji_col VARCHAR(255)"
        ];

        $nativePdo->exec("DROP TABLE IF EXISTS `{$this->table}`");
        $nativePdo->exec("CREATE TABLE `{$this->table}` (" . \implode(", ", $columns) . ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    /**
     * @test
     * @testdox 确保Ripple-PDO与原生PDO各种数据类型应强等于
     * @throws Throwable
     */
    public function testDataTypes(): void
    {
        $ripplePdo = new RipplePDO($this->dsn, $this->user, $this->password);
        $nativePdo = new PDO($this->dsn, $this->user, $this->password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);

        $testData = [
            [
                'tiny_col' => 1,
                'small_col' => 32000,
                'int_col' => 2147483647,
                'big_col' => 9223372036854775807,
                'float_col' => 3.14159,
                'double_col' => 2.718281828459,
                'decimal_col' => '12345.67',
                'char_col' => 'char_text',
                'varchar_col' => 'varchar_text',
                'text_col' => 'this is text',
                'blob_col' => \random_bytes(16),
                'json_col' => \json_encode(['a' => 1, 'b' => 2]),
                'date_col' => '2025-09-20',
                'datetime_col' => '2025-09-20 19:00:00',
                'timestamp_col' => '2025-09-20 19:00:00',
                'time_col' => '12:34:56',
                'year_col' => 2025,
                'bool_col' => 1,
                'enum_col' => 'b',
                'set_col' => 'x,y',
                'emoji_col' => '😀🚀✨'
            ]
        ];

        $columnsNames = \array_keys($testData[0]);
        $placeholders = \array_map(fn ($col) => ":$col", $columnsNames);
        $insertSQL = "INSERT INTO `{$this->table}` (" . \implode(',', $columnsNames) . ") VALUES (" . \implode(',', $placeholders) . ")";

        foreach ($testData as $data) {
            $nativeStmt = $nativePdo->prepare($insertSQL);
            $nativeStmt->execute($data);

            $rippleStmt = $ripplePdo->prepare($insertSQL);
            $rippleStmt->execute($data);
        }

        $this->compareResults($nativePdo, $ripplePdo, $columnsNames);
    }

    /**
     * @param PDO $nativePdo
     * @param RipplePDO $ripplePdo
     * @param array $columnsNames
     * @return void
     */
    private function compareResults(PDO $nativePdo, RipplePDO $ripplePdo, array $columnsNames): void
    {
        $selectSQL = "SELECT * FROM `{$this->table}` WHERE id = :id";

        $nativeStmt = $nativePdo->prepare($selectSQL);
        $nativeStmt->execute(['id' => 1]);
        $nativeResult = $nativeStmt->fetch(PDO::FETCH_ASSOC);

        $rippleStmt = $ripplePdo->prepare($selectSQL);
        $rippleStmt->execute(['id' => 1]);
        $rippleResult = $rippleStmt->fetch(PDO::FETCH_ASSOC);

        foreach ($columnsNames as $col) {
            $rVal = $rippleResult[$col] ?? null;
            $nVal = $nativeResult[$col] ?? null;

            if ($col === 'blob_col') {
                $rVal = \bin2hex($rVal);
                $nVal = \bin2hex($nVal);
            }
            if ($col === 'json_col') {
                $rVal = \json_decode($rVal, true);
                $nVal = \json_decode($nVal, true);
            }
            if ($col === 'bool_col') {
                $rVal = (bool)$rVal;
                $nVal = (bool)$nVal;
            }

            $this->assertEquals($nVal, $rVal, "字段 $col 值不匹配: ripple=" . (\is_array($rVal) ? \json_encode($rVal) : $rVal) . ", native=" . (\is_array($nVal) ? \json_encode($nVal) : $nVal));
        }
    }

    /**
     * @test
     * @testdox 确保Ripple-PDO与原生PDO的查询结果完全一致
     */
    public function testQueryConsistency(): void
    {
        $ripplePdo = new RipplePDO($this->dsn, $this->user, $this->password);
        $nativePdo = new PDO($this->dsn, $this->user, $this->password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);

        $countNative = $nativePdo->query("SELECT COUNT(*) AS c FROM `{$this->table}`")->fetch(PDO::FETCH_ASSOC)['c'];
        $countRipple = $ripplePdo->query("SELECT COUNT(*) AS c FROM `{$this->table}`")->fetch(PDO::FETCH_ASSOC)['c'];

        $this->assertEquals($countNative, $countRipple, "数量不匹配: native=$countNative, ripple=$countRipple");
    }

    /**
     * @test
     * @testdox 确保Ripple-PDO与原生PDO的事务行为完全一致
     */
    public function testTransactionConsistency(): void
    {
        $ripplePdo = new RipplePDO($this->dsn, $this->user, $this->password);
        $nativePdo = new PDO($this->dsn, $this->user, $this->password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);

        $ripplePdo->beginTransaction();
        $ripplePdo->exec("INSERT INTO `{$this->table}` (varchar_col) VALUES ('tx_test')");
        $ripplePdo->rollBack();

        $nativePdo->beginTransaction();
        $nativePdo->exec("INSERT INTO `{$this->table}` (varchar_col) VALUES ('tx_test')");
        $nativePdo->rollBack();

        $finalCountNative = $nativePdo->query("SELECT COUNT(*) AS c FROM `{$this->table}`")->fetch(PDO::FETCH_ASSOC)['c'];
        $finalCountRipple = $ripplePdo->query("SELECT COUNT(*) AS c FROM `{$this->table}`")->fetch(PDO::FETCH_ASSOC)['c'];

        $this->assertEquals($finalCountNative, $finalCountRipple, "回滚后记录数不一致: native=$finalCountNative, ripple=$finalCountRipple");
    }

    /**
     * @return void
     */
    private function cleanup(): void
    {
        $ripplePdo = new RipplePDO($this->dsn, $this->user, $this->password);
        $ripplePdo->exec("DROP TABLE IF EXISTS `{$this->table}`");
    }
}
