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
use Ripple\Database\MySQL\Data\Column;
use Ripple\Database\MySQL\Exception\MySQLException;
use Ripple\Database\MySQL\Protocol\Coder\Decode;
use Ripple\Database\MySQL\Protocol\Message\EofPacket;
use Ripple\Database\MySQL\Protocol\Message\ErrPacket;
use Ripple\Database\MySQL\Protocol\Message\Message;
use Ripple\Database\MySQL\Protocol\Message\OkPacket;

use function ord;
use function strlen;
use function substr;
use function array_merge;
use function array_values;

class Binary implements BufferInterface
{
    /**
     * @var Column[]
     */
    protected array $columns = [];

    /**
     * @var array
     */
    protected array $rows = [];

    /**
     * @var int
     */
    protected int $rowCount = 0;

    /**
     * @var array
     */
    protected array $rowsAssoc = [];

    /**
     * @var int
     */
    protected int $columnsCount = 0;

    /**
     * @var int
     */
    protected int $columnsCounter = 0;

    /**
     * @var OkPacket|null
     */
    private ?OkPacket $okPacket = null;

    /**
     * @var ErrPacket|null
     */
    private ?ErrPacket $errPacket = null;

    /**
     * @var EofPacket|null
     */
    private ?EofPacket $eofPacket = null;

    /**
     * @param string $content
     * @return void
     * @throws MySQLException
     */
    public function filling(string &$content): void
    {
        $header = $content[0];

        // 错误检测
        if ($header === "\xFF") {
            $errPacket = ErrPacket::fromString($content);
            throw new MySQLException($errPacket);
        }

        // 数据末尾
        elseif ($header === "\xFE" && strlen($content) < 9) {
            $this->markEof(Message::decode($content));
            return;
        }

        // 操作行为, 应该只有OK
        elseif ($this->columnsCount === 0 && $header === "\x00") {
            $this->markOk(Message::decode($content));
            return;
        }

        do {
            // Step1: 则读取
            if ($this->columnsCount === 0) {
                if (strlen($content) < 1) {
                    throw new InvalidArgumentException('发现脏包,请联系开发者反馈');
                }

                $this->columnsCount = Decode::LengthEncodedInteger($content);
                if (strlen($content) >= 1) {
                    $peek = ord($content[0]);
                    if ($peek === 0 || $peek === 1) {
                        Decode::FixedLengthInteger($content, 1); // 消费 metadata_follows
                    }
                }
            }

            // Step2: 解析列定义
            elseif ($this->columnsCounter < $this->columnsCount) {
                if (strlen($content) < 10) {
                    throw new InvalidArgumentException('发现脏包,请联系开发者反馈');
                }

                $this->columns[] = Column::fromString($content);
                $this->columnsCounter++;
                $content = substr($content, 2); // 0x00 0x00
            }

            // Step4: 填充数据
            else {
                // 消费一个固定的0x00开头
                $content = substr($content, 1);

                /**
                 * 空位图消费
                 *
                 * NULL-Bitmap
                 * The binary protocol sends NULL values as bits inside a bitmap instead of a full byte as the Text Resultset Row does. If many NULL values are sent, it is more efficient than the old way.
                 *
                 * Caution
                 * For the Binary Protocol Resultset Row the num_fields and the field_pos need to add a offset of 2. For COM_STMT_EXECUTE this offset is 0.
                 * The NULL-bitmap needs enough space to store a possible NULL bit for each column that is sent. Its space is calculated with:
                 *
                 * NULL-bitmap-bytes = (num_fields + 7 + offset) / 8
                 */
                $nullBitmapLength = (int)(($this->columnsCount + 7) / 8);

                // 移动指针
                $nullBitmapBytes = substr($content, 0, $nullBitmapLength);
                $content = substr($content, $nullBitmapLength);

                $nullBitmap = 0;
                for ($i = 0; $i < $nullBitmapLength; $i++) {
                    $nullBitmap |= (ord($nullBitmapBytes[$i]) << ($i * 8));
                }

                // 消费row
                $row = [];
                $rowsAssoc = [];
                foreach ($this->columns as $index => $column) {
                    if (($nullBitmap & (1 << ($index + 2))) !== 0) {
                        $row[] = null;
                        $rowsAssoc[$column->name] = null;
                        continue;
                    }

                    $row[] = $value = $column->decode($content);
                    $rowsAssoc[$column->name] = $value;
                }

                $this->rows[] = $row;
                $this->rowsAssoc[] = $rowsAssoc;
            }
        } while ($content);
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
        $this->rowCount = $packet->affectedRows;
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
            AbstractResultSet::ASSOC_OBJ => (object) $row,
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
        return $this->rowCount;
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
