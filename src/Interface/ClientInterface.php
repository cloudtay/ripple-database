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

namespace Ripple\Database\Interface;

use Closure;
use Ripple\Database\Exception\DatabaseException;

interface ClientInterface
{
    /**
     * 建立与数据库的连接
     * @throws DatabaseException
     */
    public function connect(): void;

    /**
     * 关闭数据库连接
     * @throws DatabaseException
     */
    public function disconnect(): void;

    /**
     * 判断是否已连接
     * @return bool
     */
    public function isConnected(): bool;

    /**
     * 检测数据库连接是否可用
     * @return bool
     * @throws DatabaseException
     */
    public function ping(): bool;

    /**
     * 执行 SQL 查询
     * @param string $sql
     * @param array $params
     * @return AbstractResultSet
     * @throws DatabaseException
     */
    public function query(string $sql, array $params = []): AbstractResultSet;

    /**
     * 准备预处理语句
     * @param string $sql
     * @return StatementInterface
     * @throws DatabaseException
     */
    public function prepare(string $sql): StatementInterface;

    /**
     * 开始事务
     * @throws DatabaseException
     */
    public function beginTransaction(): void;

    /**
     * 提交事务
     * @throws DatabaseException
     */
    public function commit(): void;

    /**
     * 回滚事务
     * @throws DatabaseException
     */
    public function rollback(): void;

    /**
     * 在事务中执行闭包
     * @param Closure $callback
     * @throws DatabaseException
     */
    public function transaction(Closure $callback): void;
}
