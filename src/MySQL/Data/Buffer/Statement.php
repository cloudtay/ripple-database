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

use Ripple\Database\Interface\AbstractResultSet;
use Ripple\Database\Interface\BufferInterface;
use Ripple\Database\Interface\StatementInterface;
use Ripple\Database\MySQL\Client;
use Ripple\Database\MySQL\Data\Column;
use Ripple\Database\MySQL\Protocol\Coder\ProtocolBinary;
use Ripple\Database\MySQL\Exception\MySQLException;
use Ripple\Database\MySQL\Protocol\Message\EofPacket;
use Ripple\Database\MySQL\Protocol\Message\OkPacket;
use Ripple\Database\MySQL\Protocol\Message\StatementOkPacket;
use Ripple\Database\MySQL\Protocol\Coder\Encode;
use Ripple\Database\MySQL\Constant\Type;
use RuntimeException;
use InvalidArgumentException;

use function count;
use function implode;
use function intval;
use function preg_match_all;
use function range;
use function array_key_exists;
use function is_string;
use function preg_replace_callback;
use function is_int;
use function pack;

class Statement implements BufferInterface, StatementInterface
{
    /**
     * @var StatementOkPacket
     */
    protected StatementOkPacket $statementOk;

    /**
     * @var Column[]
     */
    protected array $columns = [];

    /**
     * @var Column[]
     */
    protected array $params = [];

    /**
     * @var int
     */
    protected int $paramsCounter = 0;

    /**
     * @var int
     */
    protected int $columnsCounter = 0;

    /**
     * @var bool
     */
    protected bool $complete = false;

    /**
     * @var OkPacket
     */
    protected OkPacket $okPacket;

    /**
     * @var array
     */
    private array $placeholders = [];

    /**
     * @var ?Binary
     */
    public ?Binary $resultSet;

    /**
     * @param string $sql
     * @param Client $connection
     */
    public function __construct(protected string $sql, protected readonly Client $connection)
    {
        $this->sql = $this->normalizeSqlParams($sql);
        $this->connection->request(Client::COM_STMT_PREPARE, $this->sql, $this);
    }

    /**
     * @param string $content
     * @return void
     * @throws MySQLException
     */
    public function filling(string &$content): void
    {
        // Step 1: 填充参数定义
        if ($this->paramsCounter < $this->statementOk->paramsCount) {
            $this->fillingParam($content);
            return;
        }

        // Step 2: 填充列定义
        if ($this->columnsCounter < $this->statementOk->columnsCount) {
            $this->fillingColumn($content);
            return;
        }

        $this->resultSet->filling($content);
        $this->complete = $this->resultSet->isComplete();
    }

    /**
     * @return bool
     */
    public function isComplete(): bool
    {
        return $this->complete;
    }

    /**
     * 返回一行数据
     * @param int $type
     * @param int $offset
     * @return array|object|null
     */
    public function fetch(int $type = AbstractResultSet::ASSOC_DEFAULT, int $offset = 0): array|object|null
    {
        return $this->resultSet->fetch($type);
    }

    /**
     * 返回所有行
     * @param int $type
     * @return array
     */
    public function fetchAll(int $type = AbstractResultSet::ASSOC_DEFAULT): array
    {
        return $this->resultSet->fetchAll($type);
    }

    /**
     * 返回列数
     */
    public function columnCount(): int
    {
        return $this->resultSet->columnCount();
    }

    /**
     * @return int
     */
    public function rowCount(): int
    {
        return $this->resultSet->rowCount();
    }

    /**
     * @param EofPacket $packet
     * @return static
     */
    public function markEof(EofPacket $packet): static
    {
        $this->resultSet->markEof($packet);
        return $this;
    }

    /**
     * @param OkPacket $packet
     * @return static
     */
    public function markOk(OkPacket $packet): static
    {
        $this->okPacket = $packet;
        return $this;
    }

    /**
     * 执行预处理语句
     * @param array $params
     * @return static
     * @throws MySQLException
     */
    public function execute(array $params = []): static
    {
        if (!isset($this->statementOk)) {
            throw new RuntimeException('Statement not prepared properly');
        }

        foreach ($params as $k => $v) {
            if (is_int($k)) {
                continue;
            }
            if ($k[0] !== ':') {
                unset($params[$k]);
                $params[":{$k}"] = $v;
            }
        }

        $sortParams = [];
        foreach ($this->placeholders as $index => $placeholderKey) {
            if (is_string($placeholderKey)) {
                // 命名参数
                if (!array_key_exists($placeholderKey, $params)) {
                    throw new InvalidArgumentException("缺少参数 $placeholderKey");
                }
                $sortParams[] = $params[$placeholderKey];
            } else {
                // 无名参数
                if (!array_key_exists($index, $params)) {
                    throw new InvalidArgumentException("缺少第 {$index} 个参数");
                }
                $sortParams[] = $params[$index];
            }
        }

        $packet[] = Encode::FixedLengthInteger($this->statementOk->stmtId, 4);
        $packet[] = Encode::FixedLengthInteger(0, 1);
        $packet[] = Encode::FixedLengthInteger(1, 4);

        $paramCount = count($sortParams);
        if ($paramCount !== $this->statementOk->paramsCount) {
            throw new InvalidArgumentException('Parameter count mismatch');
        }

        if ($paramCount > 0) {
            $nullBitmap = 0;
            foreach ($sortParams as $index => $value) {
                if ($value === null) {
                    $nullBitmap |= (1 << ($index + 2)); // +2 偏移
                }
            }

            $nullBitmapLength = intval(($paramCount + 7) / 8);
            $packet[] = Encode::FixedLengthInteger($nullBitmap, $nullBitmapLength);
            $packet[] = Encode::FixedLengthInteger(1, 1);

            $header = '';
            $body = '';

            foreach ($sortParams as $key => $value) {
                if ($value === null) {
                    continue;
                }

                $correctType = Type::fromValue($value) ?: $this->params[$key]->type;
                $header .= Encode::FixedLengthInteger($correctType->value, 2);
                $body .= ProtocolBinary::encode($value, $correctType);
            }

            $packet[] = $header;
            $packet[] = $body;
        }

        $packetString = implode('', $packet);

        $this->resultSet = new Binary();
        $this->complete = false;
        $this->connection->request("\x17", $packetString, $this);
        return $this;
    }

    /**
     * @return void
     */
    public function close(): void
    {
        $this->connection->request("\x19", pack('V', $this->statementOk->stmtId));
    }

    /**
     * @param string $content
     * @return void
     */
    protected function fillingParam(string &$content): void
    {
        $this->params[] = Column::fromString($content);
        $this->paramsCounter++;

        if ($this->paramsCounter >= $this->statementOk->paramsCount && $this->columnsCounter >= $this->statementOk->columnsCount) {
            $this->complete = true;
        }
    }

    /**
     * @param string $content
     * @return void
     */
    protected function fillingColumn(string &$content): void
    {
        $this->columns[] = Column::fromString($content);
        $this->columnsCounter++;

        if ($this->paramsCounter === $this->statementOk->paramsCount && $this->columnsCounter === $this->statementOk->columnsCount) {
            $this->complete = true;
        }
    }

    /**
     * @param StatementOkPacket $packet
     * @return $this
     */
    public function markStatementOk(StatementOkPacket $packet): static
    {
        $this->statementOk = $packet;
        if ($packet->paramsCount === 0 && $packet->columnsCount === 0) {
            $this->complete = true;
        } else {
            $this->complete = false;
        }

        return $this;
    }

    /**
     * @param string $sql
     * @return string
     */
    private function normalizeSqlParams(string $sql): string
    {
        // 匹配命名参数 :name
        preg_match_all('/:[a-zA-Z_][a-zA-Z0-9_]*/', $sql, $namedMatches);

        // 匹配无名参数 ?
        preg_match_all('/\?/', $sql, $posMatches);

        $hasNamed = !empty($namedMatches[0]);
        $hasPositional = !empty($posMatches[0]);

        if ($hasNamed && $hasPositional) {
            throw new InvalidArgumentException("不能同时使用命名参数和无名参数");
        }

        if ($hasNamed) {
            $this->placeholders = [];
            $index = 0;
            return preg_replace_callback(
                '/:[a-zA-Z_][a-zA-Z0-9_]*/',
                function ($match) use (&$index) {
                    $this->placeholders[$index++] = $match[0]; // 保存映射
                    return '?'; // 替换成 ?
                },
                $sql
            );
        }

        if ($hasPositional) {
            $count = count($posMatches[0]);
            $this->placeholders = range(0, $count - 1);
        } else {
            $this->placeholders = [];
        }

        return $sql;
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
