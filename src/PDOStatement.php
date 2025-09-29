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

use PDO;
use Ripple\Database\Interface\StatementInterface;
use PDOStatement as PDOStatementAlias;
use Ripple\Database\Interface\AbstractResultSet;

use function array_merge;
use function array_filter;
use function array_keys;

class PDOStatement extends PDOStatementAlias
{
    /**
     * @var array
     */
    private array $params = [];

    /**
     * @param StatementInterface $statement
     * @param array|null $options
     */
    public function __construct(private readonly StatementInterface $statement, private ?array $options = [])
    {
    }

    /**
     * 执行 SQL
     * @param array|null $params
     * @return bool
     */
    public function execute(?array $params = []): bool
    {
        $result = $this->statement->execute(array_merge($this->params, $params));
        return $result->rowCount() >= 0;
    }

    /**
     * @param int|null $mode
     * @param int $cursorOrientation
     * @param int $cursorOffset
     * @return array|object|null
     */
    public function fetch(
        int|null $mode = null,
        int      $cursorOrientation = PDO::FETCH_ORI_NEXT,
        int      $cursorOffset = 0
    ): array|object|null {
        $mode = $this->options[PDO::ATTR_DEFAULT_FETCH_MODE] ?? PDO::FETCH_BOTH;

        return match ($mode) {
            PDO::FETCH_ASSOC => $this->statement->fetch(AbstractResultSet::ASSOC_ARRAY),
            PDO::FETCH_NUM => $this->statement->fetch(AbstractResultSet::ASSOC_NONE),
            PDO::FETCH_OBJ => $this->statement->fetch(AbstractResultSet::ASSOC_OBJ),
            PDO::FETCH_BOTH => $this->statement->fetch(AbstractResultSet::ASSOC_BOTH),
            default => $this->statement->fetch(AbstractResultSet::ASSOC_BOTH),
        };
    }

    /**
     * @param int $mode
     * @param mixed ...$args
     * @return array
     */
    public function fetchAll(int $mode = PDO::FETCH_BOTH, mixed ...$args): array
    {
        $mode = $this->options[PDO::ATTR_DEFAULT_FETCH_MODE] ?? PDO::FETCH_BOTH;

        return match ($mode) {
            PDO::FETCH_ASSOC => $this->statement->fetchAll(AbstractResultSet::ASSOC_ARRAY),
            PDO::FETCH_NUM => $this->statement->fetchAll(AbstractResultSet::ASSOC_NONE),
            PDO::FETCH_OBJ => $this->statement->fetchAll(AbstractResultSet::ASSOC_OBJ),
            PDO::FETCH_BOTH => $this->statement->fetchAll(AbstractResultSet::ASSOC_BOTH),
            default => $this->statement->fetchAll(AbstractResultSet::ASSOC_BOTH),
        };
    }

    /**
     * @return int
     */
    public function rowCount(): int
    {
        return $this->statement->rowCount();
    }

    /**
     * 绑定变量引用
     * @param int|string $param
     * @param mixed $var
     * @param int $type
     * @param int $maxLength
     * @param mixed|null $driverOptions
     * @return bool
     */
    public function bindParam(int|string $param, mixed &$var, int $type = PDO::PARAM_STR, int $maxLength = 0, mixed $driverOptions = null): bool
    {
        $this->params[$param] = [
            'value' => &$var,
            'isRef' => true,
            'type' => $type
        ];
        return true;
    }

    /**
     * 绑定值
     * @param int|string $param
     * @param mixed $value
     * @param int $type
     * @return bool
     */
    public function bindValue(int|string $param, mixed $value, int $type = PDO::PARAM_STR): bool
    {
        $this->params[$param] = [
            'value' => $value,
            'isRef' => false,
            'type' => $type
        ];
        return true;
    }

    /**
     * 获取列元信息
     *
     * @param int $column
     * @return array|false
     */
    public function getColumnMeta(int $column): array|false
    {
        $col = $this->statement->getColumnMeta($column);
        if ($col === false) {
            return false;
        }

        $flags = array_filter([
            'not_null' => $col['flags'] & 1,
            'primary_key' => $col['flags'] & 2,
        ]);

        return [
            'name' => $col['name'],
            'table' => $col['table'] ?? '',
            'len' => $col['columnLength'] ?? 0,
            'precision' => $col['decimals'] ?? 0,
            'native_type' => $col['type']->name,
            'flags' => array_keys($flags),
            'pdo_type' => match ($col['type']->name) {
                'LONGLONG' => PDO::PARAM_INT,
                default => PDO::PARAM_STR,
            },
        ];
    }

    /**
     * @inheritDoc..$args
     * @return void
     */
    public function setFetchMode($mode, ...$args): void
    {
        $this->options[PDO::ATTR_DEFAULT_FETCH_MODE] = $mode;
    }
}
