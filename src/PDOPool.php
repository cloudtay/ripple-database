<?php declare(strict_types=1);
/**
 * Copyright © 2024 cclilshy
 * Email: jingnigg@gmail.com
 *
 * This software is licensed under the MIT License.
 * For full license details, please visit: https://opensource.org/licenses/MIT
 *
 * By using this software, you agree to the terms of the license.
 * Contributions, suggestions, and feedback are always welcome!
 */

namespace Ripple\Database;

use PDO as PDOAlias;
use PDOStatement as PDOStatementAlias;
use SplObjectStorage;
use Exception;
use RuntimeException;
use Ripple\Sync\Channel;
use Throwable;

use function count;
use function time;
use function intval;
use function is_numeric;
use function strlen;

/**
 * PDO连接池
 */
class PDOPool extends PDOAlias
{
    /**
     * 可用连接通道
     * @var Channel<PDO>
     */
    private Channel $available;

    /**
     * 使用中的连接
     * @var SplObjectStorage<PDO, mixed>
     */
    private SplObjectStorage $used;

    /**
     * 连接最后使用时间
     * @var SplObjectStorage<PDO, int>
     */
    private SplObjectStorage $connectionLastUsed;

    /**
     * 当前连接数
     * @var int
     */
    private int $count = 0;

    /**
     * 事务连接绑定
     * @var array<int, PDO>
     */
    private array $txConnections = [];

    /**
     * 最大连接数
     * @var int|mixed
     */
    private mixed $max;

    /**
     * 最小连接数
     * @var int|mixed
     */
    private mixed $min;

    /**
     * 连接超时时间
     * @var int|mixed
     */
    private mixed $connectionTimeout;

    /**
     * @override
     * 构造函数
     * @param string $dsn 数据源名称
     * @param string|null $username 用户名
     * @param string|null $password 密码
     * @param array|null $options PDO选项, 包含连接池配置
     */
    public function __construct(
        private readonly string  $dsn,
        private readonly ?string $username = null,
        private readonly ?string $password = null,
        private ?array           $options = null
    ) {
        $options = $options ?? [];

        $this->max = $options['pool_max'] ?? 20;
        $this->min = $options['pool_min'] ?? 5;
        $this->connectionTimeout = $options['pool_connection_timeout'] ?? 300;
        $this->available = new Channel($this->max);
        $this->used = new SplObjectStorage();
        $this->connectionLastUsed = new SplObjectStorage();
        $this->init($this->min);
    }

    /**
     * 检查连接是否健康
     * @param PDO $conn 要检查的连接
     * @return bool 连接是否健康
     */
    private function isConnectionHealthy(PDO $conn): bool
    {
        try {
            $conn->query('SELECT 1');
            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * 获取一个连接执行操作
     * @return PDO
     */
    private function getConn(): PDO
    {
        $owner = \Co\current();
        $ownerId = $owner->id();

        if (isset($this->txConnections[$ownerId])) {
            $conn = $this->txConnections[$ownerId];
            $this->connectionLastUsed[$conn] = time();
            return $conn;
        }


        if (!$this->available->tryReceive($conn)) {
            if ($this->count < $this->max) {
                $conn = $this->newConn();
            } else {
                $conn = $this->available->receive();
            }
        }

        $lastUsed = $this->connectionLastUsed[$conn] ?? 0;
        $currentTime = time();
        $connectionTimeout = $this->connectionTimeout;

        if ($currentTime - $lastUsed > $connectionTimeout) {
            if (!$this->isConnectionHealthy($conn)) {
                $this->used->detach($conn);
                $this->count--;
                $conn = $this->newConn();
            }
        }

        $this->used->attach($conn);
        $this->connectionLastUsed[$conn] = time();
        return $conn;
    }

    /**
     * 归还连接
     * @param PDO $conn 要归还的连接
     * @return void
     */
    private function release(PDO $conn): void
    {
        $this->used->detach($conn);
        $this->available->send($conn);
    }

    /**
     * 创建新连接
     * @return PDO
     */
    private function newConn(): PDO
    {
        $this->count++;
        $conn = new PDO(
            $this->dsn,
            $this->username,
            $this->password,
            $this->options
        );
        $this->connectionLastUsed[$conn] = time();
        return $conn;
    }

    /**
     * 初始化连接池
     * @param int $min 最小连接数
     * @return void
     */
    private function init(int $min): void
    {
        for ($i = 0; $i < $min; $i++) {
            $conn = $this->newConn();
            $this->available->send($conn);
        }
    }

    /**
     * 获取连接池状态
     * @return array{
     *     total: int,
     *     available: int,
     *     used: int,
     *     max: int,
     *     min: int,
     *     waiting_send: int,
     *     waiting_receive: int,
     *     cleanup_waiting: int,
     *     transaction_connections: int,
     *     connection_last_used: array<PDO, int>
     * } 连接池状态信息
     */
    public function status(): array
    {
        return [
            'total' => $this->count,
            'available' => $this->available->bufferSize(),
            'used' => $this->used->count(),
            'max' => $this->max ?? 20,
            'min' => $this->min ?? 5,
            'waiting_send' => $this->available->sendWaitingCount(),
            'waiting_receive' => $this->available->receiveWaitingCount(),
            'cleanup_waiting' => 0,
            'transaction_connections' => count($this->txConnections),
            'connection_last_used' => $this->connectionLastUsed
        ];
    }

    /**
     * 关闭连接池
     * @return void
     */
    public function close(): void
    {
        $this->available->close();
    }

    /**
     * 预处理 SQL
     * @param string $query SQL查询语句
     * @param array $options PDO选项
     * @return PDOStatementAlias|false 预处理语句或false
     */
    public function prepare(string $query, array $options = []): PDOStatementAlias|false
    {
        $conn = $this->getConn();
        $statement = $conn->prepare($query, $options);

        if (!$this->inTx()) {
            $this->release($conn);
        }

        return $statement;
    }

    /**
     * 执行查询
     * @param string $query SQL查询语句
     * @param int|null $fetchMode 获取模式
     * @param mixed ...$fetchModeArgs 获取模式参数
     * @return PDOStatementAlias|false 查询结果或false
     */
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatementAlias|false
    {
        $conn = $this->getConn();
        $result = $fetchMode === null ? $conn->query($query) : $conn->query($query, $fetchMode, ...$fetchModeArgs);

        if (!$this->inTx()) {
            $this->release($conn);
        }

        return $result;
    }

    /**
     * 执行语句并返回受影响行数
     * @param string $statement SQL语句
     * @return int 受影响的行数
     */
    public function exec(string $statement): int
    {
        $conn = $this->getConn();
        $result = $conn->exec($statement);

        if (!$this->inTx()) {
            $this->release($conn);
        }

        return $result;
    }

    /**
     * 开始事务
     * @return bool 事务是否成功开始
     * @throws Exception
     */
    public function beginTransaction(): bool
    {
        $conn = $this->getConn();
        $owner = \Co\current();
        $ownerId = $owner->id();

        try {
            $result = $conn->beginTransaction();
            if ($result) {
                $this->txConnections[$ownerId] = $conn;
            }
            return $result;
        } catch (Exception $e) {
            $this->release($conn);
            throw $e;
        }
    }

    /**
     * 提交事务
     * @return bool 事务是否成功提交
     */
    public function commit(): bool
    {
        $owner = \Co\current();
        $ownerId = $owner->id();

        if (!isset($this->txConnections[$ownerId])) {
            throw new RuntimeException('No active transaction for current coroutine');
        }

        $conn = $this->txConnections[$ownerId];
        try {
            return $conn->commit();
        } finally {
            unset($this->txConnections[$ownerId]);
            $this->release($conn);
        }
    }

    /**
     * 回滚事务
     * @return bool 事务是否成功回滚
     */
    public function rollback(): bool
    {
        $owner = \Co\current();
        $ownerId = $owner->id();

        if (!isset($this->txConnections[$ownerId])) {
            throw new RuntimeException('No active transaction for current coroutine');
        }

        $conn = $this->txConnections[$ownerId];

        try {
            return $conn->rollBack();
        } finally {
            unset($this->txConnections[$ownerId]);
            $this->release($conn);
        }
    }

    /**
     * 检查是否在事务中
     * @return bool 是否在事务中
     */
    public function inTransaction(): bool
    {
        $owner = \Co\current();
        $ownerId = $owner->id();

        if (!isset($this->txConnections[$ownerId])) {
            return false;
        }

        $conn = $this->txConnections[$ownerId];
        return $conn->inTransaction();
    }

    /**
     * @return bool 是否在事务中
     * 检查当前协程是否在事务中
     * @internal
     */
    private function inTx(): bool
    {
        $owner = \Co\current();
        $ownerId = $owner->id();
        return isset($this->txConnections[$ownerId]);
    }

    /**
     * 设置PDO属性
     * @param int $attribute 属性常量
     * @param mixed $value 属性值
     * @return bool 是否设置成功
     */
    public function setAttribute(int $attribute, mixed $value): bool
    {
        $this->options[$attribute] = $value;
        for ($i = 0; $i < $this->count; $i++) {
            $conn = $this->getConn();
            $conn->setAttribute($attribute, $value);
            $this->release($conn);
        }

        return true;
    }

    /**
     * 获取 PDO 属性
     * @param int $attribute 属性常量
     * @return mixed 属性值
     */
    public function getAttribute(int $attribute): mixed
    {
        return $this->options[$attribute] ?? null;
    }

    /**
     * 获取最后插入 ID
     * @param string|null $name 序列名称
     * @return string|false 最后插入的ID或false
     */
    public function lastInsertId(?string $name = null): string|false
    {
        $conn = $this->getConn();
        $result = $conn->lastInsertId($name);

        if (!$this->inTx()) {
            $this->release($conn);
        }

        return $result;
    }

    /**
     * 获取最后一次错误代码
     * @return string|null 错误代码或null
     */
    public function errorCode(): ?string
    {
        $conn = $this->getConn();
        $result = $conn->errorCode();

        if (!$this->inTx()) {
            $this->release($conn);
        }

        return $result;
    }

    /**
     * 获取最后一次错误信息
     * @return array 错误信息数组
     */
    public function errorInfo(): array
    {
        $conn = $this->getConn();
        $result = $conn->errorInfo();

        if (!$this->inTx()) {
            $this->release($conn);
        }

        return $result;
    }

    /**
     * @param mixed $string
     * @param int $type
     * @return string|false
     */
    public function quote(mixed $string, int $type = PDOAlias::PARAM_STR): string|false
    {
        switch ($type) {
            case PDOAlias::PARAM_NULL:
                return 'NULL';
            case PDOAlias::PARAM_INT:
                if (is_numeric($string)) {
                    return (string)intval($string);
                }
                return false;
            case PDOAlias::PARAM_BOOL:
                return $string ? '1' : '0';
            case PDOAlias::PARAM_STR:
            default:
                $string = (string)$string;
                $escaped = '';
                $len = strlen($string);
                for ($i = 0; $i < $len; $i++) {
                    $c = $string[$i];
                    if ($c === "\0") {
                        $escaped .= '\\0';
                    } elseif ($c === "\n") {
                        $escaped .= '\\n';
                    } elseif ($c === "\r") {
                        $escaped .= '\\r';
                    } elseif ($c === '\\') {
                        $escaped .= '\\\\';
                    } elseif ($c === '\'') {
                        $escaped .= '\\\'';
                    } elseif ($c === '"') {
                        $escaped .= '\\"';
                    } else {
                        $escaped .= $c;
                    }
                }
                return "'$escaped'";
        }
    }

    /**
     * 获取可用驱动列表
     * @return array 可用驱动列表
     */
    public static function getAvailableDrivers(): array
    {
        return ['mysql'];
    }

    /**
     * 通过 DSN 创建连接池
     * @param string $dsn 数据源名称
     * @param string|null $username 用户名
     * @param string|null $password 密码
     * @param array|null $options PDO选项, 包含连接池配置
     * @return static 连接池实例
     */
    public static function connect(string $dsn, ?string $username = null, ?string $password = null, ?array $options = null): static
    {
        return new static($dsn, $username, $password, $options);
    }
}
