<?php declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use PHPUnit\Framework\TestCase;
use Ripple\Database\PDOPool;
use Ripple\Sync\Channel;
use Ripple\Sync\WaitGroup;

use function Co\go;

final class PoolTransactionTest extends TestCase
{
    private string $dsn;
    private string $user;
    private string $password;
    private string $table = 'pool_transaction_test';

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
        $pool = new PDOPool($this->dsn, $this->user, $this->password);
        $pool->exec("DROP TABLE IF EXISTS `{$this->table}`");
        $pool->exec("CREATE TABLE `{$this->table}` (
            id INT AUTO_INCREMENT PRIMARY KEY,
            coroutine_id INT,
            connection_id INT,
            operation VARCHAR(50),
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB");

        $pool->close();
    }

    /**
     * @test
     * @testdox 同一事务内始终得到相同数据库连接
     * @throws Exception
     */
    public function testTransactionConnectionConsistency(): void
    {
        $pool = new PDOPool($this->dsn, $this->user, $this->password, [
            'pool_max' => 3,
            'pool_min' => 1
        ]);

        $connectionIds = [];
        $coroutineId = \Co\current()->id();

        $pool->beginTransaction();
        $connectionId = $pool->query("SELECT CONNECTION_ID()")->fetch(PDO::FETCH_BOTH)[0];
        $connectionIds[] = $connectionId;

        for ($i = 0; $i < 5; $i++) {
            $currentConnectionId = $pool->query("SELECT CONNECTION_ID()")->fetch(PDO::FETCH_BOTH)[0];
            $connectionIds[] = $currentConnectionId;
        }

        $pool->commit();

        $allSame = \count(\array_unique($connectionIds)) === 1;
        $this->assertTrue($allSame, "事务内使用了不同连接: " . \implode(', ', \array_unique($connectionIds)));

        $pool->close();
    }

    /**
     * @test
     * @testdox 并发事务进行且保持连接一致性
     */
    public function testConcurrentTransactions(): void
    {
        $pool = new PDOPool($this->dsn, $this->user, $this->password, [
            'pool_max' => 5,
            'pool_min' => 2
        ]);

        $waitGroup = new WaitGroup();
        $channel = new Channel(10);
        $transactionResults = [];

        for ($i = 0; $i < 5; $i++) {
            $waitGroup->add(1);
            go(function () use ($pool, $waitGroup, $channel, $i, &$transactionResults) {
                try {
                    $coroutineId = \Co\current()->id();

                    $pool->beginTransaction();

                    $transactionConnectionId1 = $pool->query("SELECT CONNECTION_ID()")->fetch(PDO::FETCH_BOTH)[0];

                    $transactionConnectionId2 = $pool->query("SELECT CONNECTION_ID()")->fetch(PDO::FETCH_BOTH)[0];

                    $connectionConsistent = $transactionConnectionId1 === $transactionConnectionId2;

                    $stmt = $pool->prepare("INSERT INTO `{$this->table}` (coroutine_id, connection_id, operation) VALUES (?, ?, ?)");
                    $stmt->execute([$coroutineId, $transactionConnectionId1, "transaction_test"]);

                    $pool->commit();

                    $transactionResults[] = [
                        'coroutine_id' => $coroutineId,
                        'transaction_connection_1' => $transactionConnectionId1,
                        'transaction_connection_2' => $transactionConnectionId2,
                        'connection_consistent' => $connectionConsistent,
                        'success' => true
                    ];

                } catch (Exception $e) {
                    $pool->rollback();
                    $transactionResults[] = [
                        'coroutine_id' => \Co\current()->id(),
                        'success' => false,
                        'error' => $e->getMessage()
                    ];
                }

                $waitGroup->done();
                $channel->send($i);
            });
        }

        $waitGroup->wait();

        for ($i = 0; $i < 5; $i++) {
            $channel->receive();
        }

        $successCount = \count(\array_filter($transactionResults, fn ($r) => $r['success']));
        $this->assertGreaterThanOrEqual(4, $successCount, "只有 $successCount 个事务成功");

        $consistentCount = 0;
        foreach ($transactionResults as $result) {
            if ($result['success'] && $result['connection_consistent']) {
                $consistentCount++;
            }
        }

        $this->assertGreaterThanOrEqual(4, $consistentCount, "只有 $consistentCount 个事务连接一致");
        $pool->close();
    }

    /**
     * @test
     * @testdox 事务回滚能正确撤销未提交的变更
     * @throws Exception
     */
    public function testTransactionIsolation(): void
    {
        $pool = new PDOPool($this->dsn, $this->user, $this->password, [
            'pool_max' => 3,
            'pool_min' => 1
        ]);

        $pool->exec("DELETE FROM `{$this->table}`");

        $pool->beginTransaction();
        $stmt = $pool->prepare("INSERT INTO `{$this->table}` (coroutine_id, connection_id, operation) VALUES (?, ?, ?)");
        $stmt->execute([999, 999, "isolation_test"]);

        $countBeforeRollback = $pool->query("SELECT COUNT(*) as count FROM `{$this->table}`")->fetch()['count'];

        $pool->rollback();

        $countAfterRollback = $pool->query("SELECT COUNT(*) as count FROM `{$this->table}`")->fetch()['count'];

        $this->assertGreaterThan(0, $countBeforeRollback, "回滚前应该有记录");
        $this->assertEquals(0, $countAfterRollback, "事务隔离失败: 回滚前=$countBeforeRollback, 回滚后=$countAfterRollback");

        $pool->close();
    }

    /**
     * @test
     * @testdox 事务中的CRUD操作应保持数据一致性
     * @throws Exception
     */
    public function testTransactionCrudOperations(): void
    {
        $pool = new PDOPool($this->dsn, $this->user, $this->password, [
            'pool_max' => 3,
            'pool_min' => 1
        ]);

        $pool->exec("DELETE FROM `{$this->table}`");

        $pool->beginTransaction();

        $stmt = $pool->prepare("INSERT INTO `{$this->table}` (coroutine_id, connection_id, operation) VALUES (?, ?, ?)");
        $stmt->execute([100, 100, "create_test"]);
        $insertId = $pool->lastInsertId();
        $this->assertGreaterThan(0, $insertId, "事务中插入操作失败");

        $stmt = $pool->prepare("SELECT * FROM `{$this->table}` WHERE id = ?");
        $stmt->execute([$insertId]);
        $result = $stmt->fetch();
        $this->assertEquals(100, $result['coroutine_id'], "事务中查询结果不匹配");
        $this->assertEquals("create_test", $result['operation'], "事务中查询结果不匹配");

        $stmt = $pool->prepare("UPDATE `{$this->table}` SET operation = ? WHERE id = ?");
        $stmt->execute(["updated_test", $insertId]);
        $affectedRows = $stmt->rowCount();
        $this->assertEquals(1, $affectedRows, "事务中更新操作影响行数不正确");

        $stmt = $pool->prepare("SELECT * FROM `{$this->table}` WHERE id = ?");
        $stmt->execute([$insertId]);
        $result = $stmt->fetch();
        $this->assertEquals("updated_test", $result['operation'], "事务中更新后查询结果不匹配");

        $pool->commit();

        $stmt = $pool->prepare("SELECT * FROM `{$this->table}` WHERE id = ?");
        $stmt->execute([$insertId]);
        $result = $stmt->fetch();
        $this->assertEquals("updated_test", $result['operation'], "事务提交后数据不一致");

        $pool->close();
    }

    /**
     * @test
     * @testdox 事务中批量操作应保持原子性
     * @throws Exception
     */
    public function testTransactionBatchOperations(): void
    {
        $pool = new PDOPool($this->dsn, $this->user, $this->password, [
            'pool_max' => 3,
            'pool_min' => 1
        ]);

        $pool->exec("DELETE FROM `{$this->table}`");

        $pool->beginTransaction();

        $stmt = $pool->prepare("INSERT INTO `{$this->table}` (coroutine_id, connection_id, operation) VALUES (?, ?, ?)");
        for ($i = 1; $i <= 5; $i++) {
            $stmt->execute([$i, $i * 10, "batch_test_$i"]);
        }

        $count = $pool->query("SELECT COUNT(*) as count FROM `{$this->table}`")->fetch()['count'];
        $this->assertEquals(5, $count, "批量插入操作失败");

        $stmt = $pool->prepare("UPDATE `{$this->table}` SET operation = ? WHERE coroutine_id = ?");
        for ($i = 1; $i <= 5; $i++) {
            $stmt->execute(["updated_batch_$i", $i]);
        }

        $stmt = $pool->prepare("SELECT COUNT(*) as count FROM `{$this->table}` WHERE operation LIKE 'updated_batch_%'");
        $stmt->execute();
        $updatedCount = $stmt->fetch()['count'];
        $this->assertEquals(5, $updatedCount, "批量更新操作失败");

        $pool->commit();

        $finalCount = $pool->query("SELECT COUNT(*) as count FROM `{$this->table}`")->fetch()['count'];
        $this->assertEquals(5, $finalCount, "事务提交后数据不一致");

        $pool->close();
    }

    /**
     * @test
     * @testdox 事务失败时应正确回滚所有操作
     * @throws Exception
     */
    public function testTransactionFailureRollback(): void
    {
        $pool = new PDOPool($this->dsn, $this->user, $this->password, [
            'pool_max' => 3,
            'pool_min' => 1
        ]);

        $pool->exec("DELETE FROM `{$this->table}`");

        $pool->beginTransaction();

        $stmt = $pool->prepare("INSERT INTO `{$this->table}` (coroutine_id, connection_id, operation) VALUES (?, ?, ?)");
        $stmt->execute([200, 200, "before_failure"]);
        $stmt->execute([201, 201, "before_failure_2"]);

        try {
            $stmt = $pool->prepare("INSERT INTO `{$this->table}` (coroutine_id, connection_id, operation) VALUES (?, ?, ?)");
            $stmt->execute([null, null, "failure_test"]);
        } catch (Exception $e) {

        }


        $pool->rollback();

        $count = $pool->query("SELECT COUNT(*) as count FROM `{$this->table}`")->fetch()['count'];
        $this->assertEquals(0, $count, "事务回滚后数据仍存在");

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
