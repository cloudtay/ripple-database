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

namespace Ripple\Database\MySQL\Data\Buffer;

use InvalidArgumentException;
use Ripple\Database\Interface\AbstractResultSet;
use Ripple\Database\Interface\BufferInterface;
use Ripple\Database\MySQL\Constant\Capabilities;
use Ripple\Database\MySQL\Data\Column;
use Ripple\Database\MySQL\Client;
use Ripple\Database\MySQL\Protocol\Coder\Decode;
use Ripple\Database\MySQL\Protocol\Message\EofPacket;
use Ripple\Database\MySQL\Protocol\Message\ErrPacket;
use Ripple\Database\MySQL\Protocol\Message\OkPacket;

use function array_merge;
use function array_values;

class Text implements BufferInterface
{
    /*** @var Column[] $columns */
    protected array $columns = [];

    /*** @var array */
    protected array $rows = [];

    /*** @var array */
    protected array $rowsAssoc = [];

    /*** @var int */
    protected int $columnsCount;

    /*** @var int */
    protected int $columnsCounter = 0;

    /*** @var int */
    protected int $rowsCounter = 0;

    /**
     * @var OkPacket|null
     */
    private ?OkPacket $okPacket = null;

    /**
     * @var ErrPacket|null
     */
    private ?ErrPacket $errPacket = null;

    /**
     * @var ?EofPacket
     */
    private ?EofPacket $eofPacket = null;

    /**
     * @param string $sql
     * @param Client $connection
     */
    public function __construct(public readonly string $sql, protected readonly Client $connection)
    {
    }

    /**
     * @param string $content
     * @return void
     */
    public function filling(string &$content): void
    {
        if (!isset($this->columnsCount)) {
            // Metadata is not supported by default
            if (Client::capabilities() & Capabilities::CLIENT_OPTIONAL_RESULTSET_METADATA->value) {
                $metadataFollows = Decode::FixedLengthInteger($content, 1);
            }

            // Column rows is always required
            $this->columnsCount = Decode::LengthEncodedInteger($content);
            if (empty($content)) {
                return;
            }
        }

        if ($this->columnsCounter < $this->columnsCount) {
            $this->fillingColumn($content);
        } else {
            $this->fillingRow($content);
        }
    }

    /**
     * @see https://dev.mysql.com/doc/dev/mysql-server/latest/page_protocol_com_query_response_text_resultset_row.html
     * @param string $content
     * @return void
     */
    protected function fillingColumn(string $content): void
    {
        $this->columns[] = Column::fromString($content);
        $this->columnsCounter++;
    }


    /**
     * @param string $content
     * @return void
     */
    protected function fillingRow(string $content): void
    {
        $row = [];
        $rowAssoc = [];
        foreach ($this->columns as $column) {
            $row[] = $value = $column->parse($content);
            $rowAssoc[$column->name] = $value;
        }

        $this->rows[] = $row;
        $this->rowsAssoc[] = $rowAssoc;
        $this->rowsCounter++;
    }


    /**
     * @param EofPacket $packet
     * @return mixed
     */
    public function markEof(EofPacket $packet): mixed
    {
        $this->eofPacket = $packet;
        return $this;
    }

    /**
     * @param OkPacket $packet
     * @return mixed
     */
    public function markOk(OkPacket $packet): mixed
    {
        $this->okPacket = $packet;
        return $this;
    }

    /**
     * @return bool
     */
    public function isComplete(): bool
    {
        return $this->okPacket || $this->errPacket || $this->eofPacket;
    }

    /**
     * 返回一行数据
     * @param int $type
     * @param int $offset
     * @return array|object|null
     */
    public function fetch(int $type = AbstractResultSet::ASSOC_DEFAULT, int $offset = 0): array|object|null
    {
        if (!$row = $this->rowsAssoc[$offset] ?? null) {
            return null;
        }

        return match ($type) {
            AbstractResultSet::ASSOC_NONE => array_values($row),
            AbstractResultSet::ASSOC_BOTH => array_merge($this->rows[$offset], $row),
            AbstractResultSet::ASSOC_OBJ => (object)$row,
            AbstractResultSet::ASSOC_ARRAY => $row,
            default => throw new InvalidArgumentException('')
        };
    }

    /**
     * 返回所有行
     * @param int $type
     * @return array
     */
    public function fetchAll(int $type = AbstractResultSet::ASSOC_DEFAULT): array
    {
        $offset = 0;
        if ($type === AbstractResultSet::ASSOC_ARRAY) {
            return $this->rowsAssoc;
        }

        $result = [];
        while ($row = $this->fetch($type, $offset++)) {
            $result[] = $row;
        }
        return $result;
    }

    /**
     * 返回列数
     */
    public function columnCount(): int
    {
        return $this->columnsCount;
    }

    /**
     * @return int
     */
    public function rowCount(): int
    {
        return $this->okPacket->affectedRows;
    }

    /**
     * @param int $column
     * @return array|false
     */
    public function getColumnMeta(int $column): array|false
    {
        if (!isset($this->columns[$column])) {
            return false;
        }
        return (array)$this->columns[$column];
    }
}
