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

use Ripple\Database\MySQL\Exception\MySQLException;
use Ripple\Database\MySQL\Protocol\Message\EofPacket;
use Ripple\Database\MySQL\Protocol\Message\OkPacket;

interface BufferInterface
{
    /**
     * @param string $content
     * @return void
     *@throws MySQLException
     */
    public function filling(string &$content): void;

    /**
     * @param EofPacket $packet
     * @return mixed
     */
    public function markEof(EofPacket $packet): mixed;

    /**
     * @param OkPacket $packet
     * @return mixed
     */
    public function markOk(OkPacket $packet): mixed;

    /**
     * Whether the heap has received enough information and is complete.
     */
    public function isComplete(): bool;

    /**
     * 返回一行数据
     * @param int $type
     * @param int $offset
     * @return array|object|null
     */
    public function fetch(int $type = AbstractResultSet::ASSOC_DEFAULT, int $offset = 0): array|object|null;

    /**
     * 返回所有行
     * @param int $type
     * @return array
     */
    public function fetchAll(int $type = AbstractResultSet::ASSOC_DEFAULT): array;

    /**
     * 返回列数
     */
    public function columnCount(): int;

    /**
     * @return int
     */
    public function rowCount(): int;

    /**
     * @param int $column
     * @return array|false
     */
    public function getColumnMeta(int $column): array|false;
}
