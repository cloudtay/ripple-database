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

abstract class AbstractResultSet
{
    public const ASSOC_NONE = 0;

    public const ASSOC_BOTH = 1;

    public const ASSOC_OBJ = 2;

    public const ASSOC_ARRAY = 3;

    public const ASSOC_DEFAULT = AbstractResultSet::ASSOC_BOTH;

    /**
     * @param BufferInterface $buffer
     */
    public function __construct(protected BufferInterface $buffer)
    {
    }

    /**
     * @var Array<int,mixed>
     */
    protected array $columns = [];

    /**
     * @var array
     */
    protected array $rows = [];

    /**
     * @var array
     */
    protected array $rowsAssoc = [];

    /**
     * 当前 fetch 指针
     * @var int
     */
    protected int $offset = 0;

    /**
     * 返回一行数据
     * @param int $type
     * @return array|object|null
     */
    public function fetch(int $type = self::ASSOC_DEFAULT): array|object|null
    {
        return $this->buffer->fetch($type, $this->offset++);
    }

    /**
     * 返回所有行
     * @param int $type
     * @return array
     */
    public function fetchAll(int $type = self::ASSOC_DEFAULT): array
    {
        return $this->buffer->fetchAll($type);
    }

    /**
     * 重置指针
     */
    public function rewind(): void
    {
        $this->offset = 0;
    }

    /**
     * 返回列数
     */
    public function columnCount(): int
    {
        return $this->buffer->columnCount();
    }

    /**
     * @return int
     */
    public function rowCount(): int
    {
        return $this->buffer->rowCount();
    }

    /**
     * @param int $column
     * @return array|false
     */
    public function getColumnMeta(int $column): array|false
    {
        return $this->buffer->getColumnMeta($column);
    }
}
