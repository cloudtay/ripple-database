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
use PDOStatement as PDOStatementAlias;
use Ripple\Database\Interface\AbstractResultSet;

use function array_filter;
use function array_keys;

class ResultStatement extends PDOStatementAlias
{
    /**
     * @param AbstractResultSet $resultSet
     * @param array|null $options
     */
    public function __construct(private readonly AbstractResultSet $resultSet, private readonly ?array $options = [])
    {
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
        $mode ??= $this->options[PDO::ATTR_DEFAULT_FETCH_MODE] ?? PDO::FETCH_BOTH;

        return match ($mode) {
            PDO::FETCH_ASSOC => $this->resultSet->fetch(AbstractResultSet::ASSOC_ARRAY),
            PDO::FETCH_NUM => $this->resultSet->fetch(AbstractResultSet::ASSOC_NONE),
            PDO::FETCH_OBJ => $this->resultSet->fetch(AbstractResultSet::ASSOC_OBJ),
            PDO::FETCH_BOTH => $this->resultSet->fetch(AbstractResultSet::ASSOC_BOTH),
            default => $this->resultSet->fetch(AbstractResultSet::ASSOC_BOTH),
        };
    }

    /**
     * @param int $mode
     * @param mixed ...$args
     * @return array
     */
    public function fetchAll(int $mode = PDO::FETCH_BOTH, mixed ...$args): array
    {
        $mode ??= $this->options[PDO::ATTR_DEFAULT_FETCH_MODE] ?? PDO::FETCH_BOTH;

        return match ($mode) {
            PDO::FETCH_ASSOC => $this->resultSet->fetchAll(AbstractResultSet::ASSOC_ARRAY),
            PDO::FETCH_NUM => $this->resultSet->fetchAll(AbstractResultSet::ASSOC_NONE),
            PDO::FETCH_OBJ => $this->resultSet->fetchAll(AbstractResultSet::ASSOC_OBJ),
            PDO::FETCH_BOTH => $this->resultSet->fetchAll(AbstractResultSet::ASSOC_BOTH),
            default => $this->resultSet->fetchAll(AbstractResultSet::ASSOC_BOTH),
        };
    }

    /**
     * @return int
     */
    public function rowCount(): int
    {
        return $this->resultSet->rowCount();
    }

    /**
     * 获取列元信息
     *
     * @param int $column
     * @return array|false
     */
    public function getColumnMeta(int $column): array|false
    {
        $col = $this->resultSet->getColumnMeta($column);
        if ($col === false) {
            return false;
        }

        $flags = array_filter([
            'not_null'    => $col['flags'] & 1,
            'primary_key' => $col['flags'] & 2,
        ]);

        return [
            'name'        => $col['name'],
            'table'       => $col['table'] ?? '',
            'len'         => $col['columnLength'] ?? 0,
            'precision'   => $col['decimals'] ?? 0,
            'native_type' => $col['type']->name,
            'flags'       => array_keys($flags),
            'pdo_type'    => match ($col['type']->name) {
                'LONGLONG' => PDO::PARAM_INT,
                default    => PDO::PARAM_STR,
            },
        ];
    }
}
