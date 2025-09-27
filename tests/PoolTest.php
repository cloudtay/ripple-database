<?php declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use PHPUnit\Framework\TestCase;
use Ripple\Database\PDOPool;
use Ripple\Sync\WaitGroup;

use function Co\go;

final class PoolTest extends TestCase
{
    private string $dsn;
    private string $user;
    private string $password;
    private string $table = 'pool_usage_test';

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
        $pool = new PDOPool($this->dsn, $this->user, $this->password, [
            'pool_max' => 5,
            'pool_min' => 2
        ]);

        $pool->exec("DROP TABLE IF EXISTS `{$this->table}`");
        $pool->exec("CREATE TABLE `{$this->table}` (
            id INT AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(100) NOT NULL,
            value INT NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB");

        $pool->close();
    }

    /**
     * @test
     * @testdox 连接池基础插入和查询操作
     */
    public function testPoolBasicUsage(): void
    {
        $pool = new PDOPool($this->dsn, $this->user, $this->password, [
            'pool_max' => 3,
            'pool_min' => 1
        ]);

        $stmt = $pool->prepare("INSERT INTO `{$this->table}` (name, value) VALUES (?, ?)");
        for ($i = 1; $i <= 5; $i++) {
            $stmt->execute(["Item $i", $i * 10]);
        }

        $result = $pool->query("SELECT COUNT(*) as count FROM `{$this->table}`")->fetch();
        $this->assertEquals(5, $result['count'], "期望5条记录, 实际{$result['count']}条");

        $pool->close();
    }

    /**
     * @test
     * @testdox 连接池多协程并发访问
     */
    public function testPoolConcurrentUsage(): void
    {
        $pool = new PDOPool($this->dsn, $this->user, $this->password, [
            'pool_max' => 5,
            'pool_min' => 2
        ]);

        $waitGroup = new WaitGroup();
        $successCount = 0;

        go(function () use ($pool, $waitGroup, &$successCount) {
            $waitGroup->add(1);

            try {
                $stmt = $pool->prepare("INSERT INTO `{$this->table}` (name, value) VALUES (?, ?)");
                for ($i = 1; $i <= 3; $i++) {
                    $stmt->execute(["Concurrent $i", $i * 100]);
                }
                $successCount++;
            } catch (Exception $e) {
                echo "并发插入失败: " . $e->getMessage() . "\n";
            }

            $waitGroup->done();
        });

        go(function () use ($pool, $waitGroup, &$successCount) {
            $waitGroup->add(1);

            try {
                $result = $pool->query("SELECT COUNT(*) as count FROM `{$this->table}`")->fetch();
                if ($result['count'] > 0) {
                    $successCount++;
                }
            } catch (Exception $e) {
                echo "并发查询失败: " . $e->getMessage() . "\n";
            }

            $waitGroup->done();
        });

        $waitGroup->wait();
        $this->assertGreaterThanOrEqual(1, $successCount, "并发操作失败");
        $pool->close();
    }

    /**
     * @test
     * @testdox 连接池CRUD操作完整性测试
     */
    public function testPoolCrudOperations(): void
    {
        $pool = new PDOPool($this->dsn, $this->user, $this->password, [
            'pool_max' => 3,
            'pool_min' => 1
        ]);

        $stmt = $pool->prepare("INSERT INTO `{$this->table}` (name, value) VALUES (?, ?)");
        $stmt->execute(["Test Item", 100]);
        $insertId = $pool->lastInsertId();
        $this->assertGreaterThan(0, $insertId, "插入操作失败");

        $stmt = $pool->prepare("SELECT * FROM `{$this->table}` WHERE id = ?");
        $stmt->execute([$insertId]);
        $result = $stmt->fetch();
        $this->assertEquals("Test Item", $result['name'], "查询结果不匹配");
        $this->assertEquals(100, $result['value'], "查询结果不匹配");

        $stmt = $pool->prepare("UPDATE `{$this->table}` SET name = ?, value = ? WHERE id = ?");
        $stmt->execute(["Updated Item", 200, $insertId]);
        $affectedRows = $stmt->rowCount();
        $this->assertEquals(1, $affectedRows, "更新操作影响行数不正确");

        $stmt = $pool->prepare("SELECT * FROM `{$this->table}` WHERE id = ?");
        $stmt->execute([$insertId]);
        $result = $stmt->fetch();
        $this->assertEquals("Updated Item", $result['name'], "更新后查询结果不匹配");
        $this->assertEquals(200, $result['value'], "更新后查询结果不匹配");

        $stmt = $pool->prepare("DELETE FROM `{$this->table}` WHERE id = ?");
        $stmt->execute([$insertId]);
        $affectedRows = $stmt->rowCount();
        $this->assertEquals(1, $affectedRows, "删除操作影响行数不正确");

        $stmt = $pool->prepare("SELECT COUNT(*) as count FROM `{$this->table}` WHERE id = ?");
        $stmt->execute([$insertId]);
        $result = $stmt->fetch();
        $this->assertEquals(0, $result['count'], "删除后记录仍存在");

        $pool->close();
    }

    /**
     * @test
     * @testdox 连接池在协程数量超过最大连接数时的处理能力
     */
    public function testPoolOverflowHandling(): void
    {
        $pool = new PDOPool($this->dsn, $this->user, $this->password, [
            'pool_max' => 2,
            'pool_min' => 1
        ]);

        $waitGroup = new WaitGroup();
        $results = [];
        $coroutineCount = 8;

        for ($i = 0; $i < $coroutineCount; $i++) {
            go(function () use ($pool, $waitGroup, &$results, $i) {
                $waitGroup->add(1);

                $result = [
                    'coroutine_id' => $i,
                    'success' => false,
                    'error' => null,
                    'start_time' => \microtime(true)
                ];

                try {
                    $stmt = $pool->prepare("INSERT INTO `{$this->table}` (name, value) VALUES (?, ?)");
                    $stmt->execute(["Overflow Test $i", $i * 10]);
                    $result['success'] = true;
                } catch (Exception $e) {
                    $result['error'] = $e->getMessage();
                }

                $result['end_time'] = \microtime(true);
                $results[] = $result;

                $waitGroup->done();
            });
        }

        $waitGroup->wait();

        $successCount = \count(\array_filter($results, fn ($r) => $r['success']));
        $errorCount = \count(\array_filter($results, fn ($r) => !$r['success']));

        echo "总协程数: $coroutineCount\n";
        echo "成功操作: $successCount\n";
        echo "失败操作: $errorCount\n";
        echo "连接池大小: 2\n";

        foreach ($results as $result) {
            if (!$result['success']) {
                echo "协程 {$result['coroutine_id']} 失败: " . ($result['error'] ?? '未知错误') . "\n";
            }
        }

        $this->assertCount($coroutineCount, $results, "协程执行数量不匹配");

        $actualCount = $pool->query("SELECT COUNT(*) as count FROM `{$this->table}`")->fetch()['count'];
        $this->assertEquals($successCount, $actualCount, "数据一致性检查失败: 成功数=$successCount, 实际记录数=$actualCount");

        $pool->close();
    }

    /**
     * @test
     * @testdox 连接池上游制造背压的行为
     */
    public function testPoolExtremeStress(): void
    {
        $pool = new PDOPool($this->dsn, $this->user, $this->password, [
            'pool_max' => 1,
            'pool_min' => 1
        ]);

        $waitGroup = new WaitGroup();
        $results = [];
        $coroutineCount = 20;

        $startTime = \microtime(true);

        for ($i = 0; $i < $coroutineCount; $i++) {
            go(function () use ($pool, $waitGroup, &$results, $i) {
                $waitGroup->add(1);

                $result = [
                    'coroutine_id' => $i,
                    'success' => false,
                    'error' => null,
                    'start_time' => \microtime(true),
                    'timeout' => false
                ];

                try {
                    $timeout = 5;
                    $start = \microtime(true);

                    $stmt = $pool->prepare("INSERT INTO `{$this->table}` (name, value) VALUES (?, ?)");
                    $stmt->execute(["Stress Test $i", $i * 100]);

                    $result['success'] = true;
                    $result['duration'] = \microtime(true) - $start;
                } catch (Exception $e) {
                    $result['error'] = $e->getMessage();
                    $result['duration'] = \microtime(true) - $result['start_time'];

                    if ($result['duration'] > 5) {
                        $result['timeout'] = true;
                    }
                }

                $result['end_time'] = \microtime(true);
                $results[] = $result;

                $waitGroup->done();
            });
        }

        $maxWaitTime = 10;
        $waitStart = \microtime(true);

        while (\count($results) < $coroutineCount && (\microtime(true) - $waitStart) < $maxWaitTime) {
            \Co\sleep(0.01);
        }

        $totalTime = \microtime(true) - $startTime;

        $successCount = \count(\array_filter($results, fn ($r) => $r['success']));
        $errorCount = \count(\array_filter($results, fn ($r) => !$r['success']));
        $timeoutCount = \count(\array_filter($results, fn ($r) => $r['timeout']));
        $completedCount = \count($results);

        echo "总协程数: $coroutineCount\n";
        echo "完成协程数: $completedCount\n";
        echo "成功操作: $successCount\n";
        echo "失败操作: $errorCount\n";
        echo "超时操作: $timeoutCount\n";
        echo "总耗时: " . \round($totalTime, 2) . "秒\n";
        echo "连接池大小: 1\n";

        foreach ($results as $result) {
            if (!$result['success']) {
                echo "协程 {$result['coroutine_id']} 失败: " . ($result['error'] ?? '未知错误') . " (耗时: " . \round($result['duration'], 2) . "s)\n";
            }
        }

        $actualCount = $pool->query("SELECT COUNT(*) as count FROM `{$this->table}`")->fetch()['count'];
        $this->assertEquals($successCount, $actualCount, "数据一致性检查失败: 成功数=$successCount, 实际记录数=$actualCount");

        $pool->close();
    }

    /**
     * @test
     * @testdox 连接池状态查询应能正确返回配置和当前使用情况
     */
    public function testPoolStatus(): void
    {
        $pool = new PDOPool($this->dsn, $this->user, $this->password, [
            'pool_max' => 3,
            'pool_min' => 1
        ]);

        $status = $pool->status();

        $this->assertArrayHasKey('max', $status, "状态信息不完整");
        $this->assertArrayHasKey('min', $status, "状态信息不完整");
        $this->assertArrayHasKey('used', $status, "状态信息不完整");

        $this->assertEquals(3, $status['max'], "配置不匹配: max={$status['max']}");
        $this->assertEquals(1, $status['min'], "配置不匹配: min={$status['min']}");

        $pool->close();
    }

    /**
     * @return void
     */
    private function cleanup(): void
    {
        $pool = new PDOPool($this->dsn, $this->user, $this->password);
        $pool->exec("DROP TABLE IF EXISTS `{$this->table}`");
        $pool->close();
    }
}
