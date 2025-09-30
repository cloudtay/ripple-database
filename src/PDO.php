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
use Ripple\Database\Interface\ClientInterface;
use Ripple\Database\MySQL\Client;
use InvalidArgumentException;

use function strtolower;
use function intval;
use function is_numeric;
use function strlen;

/**
 * @override PDO
 */
class PDO extends PDOAlias
{
    /**
     * @var ClientInterface 数据库客户端
     */
    public readonly ClientInterface $client;

    /**
     * PDO 构造
     * @param string $dsn
     * @param string|null $username
     * @param string|null $password
     * @param array|null $options
     */
    public function __construct(
        public readonly string  $dsn,
        public readonly ?string $username = null,
        public readonly ?string $password = null,
        public ?array           $options = []
    ) {
        $config = Config::formString($this->dsn, $this->username, $this->password);
        $this->client = match (strtolower($config->driver)) {
            'mysql' => new Client($this->dsn, $this->username, $this->password, $this->options),
            default => throw new InvalidArgumentException()
        };
        $this->client->query("SET sql_mode='ANSI_QUOTES';");
    }

    /**
     *
     */
    public function __destruct()
    {
        $this->client->isConnected() && $this->client->disconnect();
    }

    /**
     * 预处理 SQL
     * @param string $query
     * @param array $options
     * @return PDOStatementAlias|false
     */
    public function prepare(string $query, array $options = []): PDOStatementAlias|false
    {
        return new PDOStatement($query, fn () => $this);
    }

    /**
     * 执行查询
     * @param string $query
     * @param int|null $fetchMode
     * @param mixed ...$fetchModeArgs
     * @return PDOStatementAlias
     */
    public function query(string $query, ?int $fetchMode = null, ...$fetchModeArgs): PDOStatementAlias
    {
        return new PDOStatement($query, fn () => $this, $this->client->query($query));
    }

    /**
     * 执行语句并返回受影响行数
     * @param string $statement
     * @return int
     */
    public function exec(string $statement): int
    {
        return $this->client->query($statement)->rowCount();
    }

    /**
     * 开始事务
     * @return bool
     */
    public function beginTransaction(): bool
    {
        $this->client->beginTransaction();
        return true;
    }

    /**
     * 提交事务
     * @return bool
     */
    public function commit(): bool
    {
        $this->client->commit();
        return true;
    }

    /**
     * 回滚事务
     * @return bool
     */
    public function rollBack(): bool
    {
        $this->client->rollBack();
        return true;
    }

    /**
     * 检查是否在事务中
     * @return bool
     */
    public function inTransaction(): bool
    {
        return $this->client->inTransaction();
    }

    /**
     * 设置 PDO 属性
     * @param int $attribute
     * @param mixed $value
     * @return bool
     */
    public function setAttribute(int $attribute, mixed $value): bool
    {
        $this->options[$attribute] = $value;
        return true;
    }

    /**
     * 获取 PDO 属性
     * @param int $attribute
     * @return mixed
     */
    public function getAttribute(int $attribute): mixed
    {
        return $this->options[$attribute] ?? null;
    }

    /**
     * 获取最后插入 ID
     * @param string|null $name
     * @return string|false
     */
    public function lastInsertId(?string $name = null): string|false
    {
        $result = $this->query("SELECT LAST_INSERT_ID();")->fetch(PDOAlias::FETCH_BOTH)[0] ?? false;
        return $result !== false ? (string)$result : false;
    }

    /**
     * 获取最后一次错误代码
     * @return string|null
     */
    public function errorCode(): ?string
    {
        return $this->client->lastErrCode ? (string)$this->client->lastErrCode : null;
    }

    /**
     * 获取最后一次错误信息
     * @return array [SQLSTATE error code, driver-specific error code, driver-specific message]
     */
    public function errorInfo(): array
    {
        return [
            $this->client->lastErrState,
            $this->client->lastErrCode,
            $this->client->lastErrMsg,
        ];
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
     * @return string[]
     */
    public static function getAvailableDrivers(): array
    {
        return ['mysql'];
    }

    /**
     * 通过 DSN 创建连接
     * @param string $dsn
     * @param string|null $username
     * @param string|null $password
     * @param array|null $options
     * @return static
     */
    public static function connect(string $dsn, ?string $username = null, ?string $password = null, ?array $options = null): static
    {
        return new static($dsn, $username, $password, $options);
    }
}
