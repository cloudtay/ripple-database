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
use Ripple\Database\Interface\AbstractResultSet;
use Ripple\Database\MySQL\Data\Buffer\Statement as MySQLStatement;
use Closure;

use function array_filter;
use function array_keys;
use function is_int;
use function is_bool;
use function is_null;
use function preg_replace_callback;
use function preg_quote;
use function preg_replace;
use function str_contains;
use function str_starts_with;
use function ksort;
use function substr;

use const ARRAY_FILTER_USE_KEY;

class PDOStatement extends PDOStatementAlias
{
    /**
     * @var array
     */
    protected array $params = [];

    /**
     * @var ?MySQLStatement
     */
    protected ?MySQLStatement $statement = null;

    /**
     * @var mixed|true
     */
    protected bool $emulate;

    /**
     * @var array
     */
    protected array $options = [];

    /**
     * @param string $sql
     * @param Closure $getter
     * @param AbstractResultSet|null $resultSet
     */
    public function __construct(
        protected string             $sql,
        protected Closure            $getter,
        protected ?AbstractResultSet $resultSet = null
    ) {
        $pdo = ($this->getter)();
        $this->options = $pdo->options;

        // 模拟prepare
        $this->emulate = $this->options[PDOAlias::ATTR_EMULATE_PREPARES] ?? true;

        // 直接有结果则直接位模拟模式
        if ($this->resultSet) {
            $this->emulate = true;
        }

        // 非模拟模式
        if (!$this->emulate) {
            $this->statement = $pdo->client->prepare($this->sql);
        }
    }

    /**
     * 执行SQL
     * @param array|null $params
     * @return bool
     */
    public function execute(?array $params = []): bool
    {
        if (!$this->emulate) {
            $result = $this->statement->execute($params);
            //            $this->statement->close();
            return $result->rowCount() >= 0;
        }

        $pdo = ($this->getter)();

        $normalizedParams = [];
        foreach ($this->params as $key => $meta) {
            $name = is_int($key) ? $key : (str_starts_with($key, ':') ? substr($key, 1) : $key);
            $value = $meta['value'];
            $normalizedParams[$name] = [
                'value' => $value,
                'type' => $meta['type'] ?? PDOAlias::PARAM_STR,
            ];
        }

        foreach ($params ?? [] as $key => $value) {
            $name = is_int($key) ? $key : (str_starts_with($key, ':') ? substr($key, 1) : $key);
            $type = PDOAlias::PARAM_STR;
            if (is_null($value)) {
                $type = PDOAlias::PARAM_NULL;
            } elseif (is_bool($value)) {
                $type = PDOAlias::PARAM_BOOL;
            } elseif (is_int($value)) {
                $type = PDOAlias::PARAM_INT;
            }

            $normalizedParams[$name] = [
                'value' => $value,
                'type' => $type,
            ];
        }

        $sql = $this->sql;

        // 问好占位符
        if (str_contains($sql, '?')) {
            $orderedValues = array_filter($normalizedParams, static function ($k) {
                return is_int($k);
            }, ARRAY_FILTER_USE_KEY);

            ksort($orderedValues);
            $cursor = 0;
            $sql = preg_replace_callback('/\?/', static function () use (&$cursor, $orderedValues, $pdo) {
                if (!isset($orderedValues[$cursor])) {
                    $cursor++;
                    return 'NULL';
                }
                $entry = $orderedValues[$cursor++];
                return $pdo->quote($entry['value'], $entry['type']);
            }, $sql);
        }

        // 命名占位符
        foreach ($normalizedParams as $k => $entry) {
            if (is_int($k)) {
                continue;
            }
            $placeholder = ':' . $k;
            $quoted = $pdo->quote($entry['value'], $entry['type']);
            $pattern = '/' . preg_quote($placeholder, '/') . '\b/';
            $sql = preg_replace($pattern, (string)$quoted, $sql);
        }

        $this->resultSet = $pdo->client->query($sql);
        return true;
    }

    /**
     * @param int|null $mode
     * @param int $cursorOrientation
     * @param int $cursorOffset
     * @return array|object|null
     */
    public function fetch(
        int|null $mode = PDOAlias::FETCH_DEFAULT,
        int      $cursorOrientation = PDOAlias::FETCH_ORI_NEXT,
        int      $cursorOffset = 0
    ): array|object|null {
        $mode = $this->options[PDOAlias::ATTR_DEFAULT_FETCH_MODE] ?? PDOAlias::FETCH_BOTH;

        if (!$this->emulate) {
            return match ($mode) {
                PDOAlias::FETCH_ASSOC => $this->statement->fetch(AbstractResultSet::ASSOC_ARRAY),
                PDOAlias::FETCH_NUM => $this->statement->fetch(AbstractResultSet::ASSOC_NONE),
                PDOAlias::FETCH_OBJ => $this->statement->fetch(AbstractResultSet::ASSOC_OBJ),
                default => $this->statement->fetch(AbstractResultSet::ASSOC_BOTH),
            };
        }

        return match ($mode) {
            PDOAlias::FETCH_ASSOC => $this->resultSet?->fetch(AbstractResultSet::ASSOC_ARRAY),
            PDOAlias::FETCH_NUM => $this->resultSet?->fetch(AbstractResultSet::ASSOC_NONE),
            PDOAlias::FETCH_OBJ => $this->resultSet?->fetch(AbstractResultSet::ASSOC_OBJ),
            default => $this->resultSet?->fetch(AbstractResultSet::ASSOC_BOTH),
        };
    }

    /**
     * @param int $mode
     * @param mixed ...$args
     * @return array
     */
    public function fetchAll(int $mode = PDOAlias::FETCH_DEFAULT, mixed ...$args): array
    {
        $mode = $this->options[PDOAlias::ATTR_DEFAULT_FETCH_MODE] ?? PDOAlias::FETCH_BOTH;

        if (!$this->emulate) {
            return match ($mode) {
                PDOAlias::FETCH_ASSOC => $this->statement->fetchAll(AbstractResultSet::ASSOC_ARRAY),
                PDOAlias::FETCH_NUM => $this->statement->fetchAll(AbstractResultSet::ASSOC_NONE),
                PDOAlias::FETCH_OBJ => $this->statement->fetchAll(AbstractResultSet::ASSOC_OBJ),
                default => $this->statement->fetchAll(AbstractResultSet::ASSOC_BOTH),
            };
        }

        return match ($mode) {
            PDOAlias::FETCH_ASSOC => $this->resultSet?->fetchAll(AbstractResultSet::ASSOC_ARRAY) ?? [],
            PDOAlias::FETCH_NUM => $this->resultSet?->fetchAll(AbstractResultSet::ASSOC_NONE) ?? [],
            PDOAlias::FETCH_OBJ => $this->resultSet?->fetchAll(AbstractResultSet::ASSOC_OBJ) ?? [],
            default => $this->resultSet?->fetchAll(AbstractResultSet::ASSOC_BOTH) ?? [],
        };
    }

    /**
     * @return int
     */
    public function rowCount(): int
    {
        if ($this->emulate) {
            return $this->resultSet?->rowCount() ?? 0;
        }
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
    public function bindParam(mixed $param, mixed &$var, int $type = PDOAlias::PARAM_STR, int $maxLength = 0, mixed $driverOptions = null): bool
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
    public function bindValue(mixed $param, mixed $value, int $type = PDOAlias::PARAM_STR): bool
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
     * @param int $column
     * @return array|false
     */
    public function getColumnMeta(int $column): array|false
    {
        if ($this->emulate) {
            $col = $this->resultSet?->getColumnMeta($column);
        } else {
            $col = $this->statement->getColumnMeta($column);
        }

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
                'LONGLONG' => PDOAlias::PARAM_INT,
                default => PDOAlias::PARAM_STR,
            },
        ];
    }

    /**
     * @inheritDoc
     * @return void
     */
    public function setFetchMode($mode = PDOAlias::FETCH_CLASS, mixed ...$args): bool
    {
        $this->options[PDOAlias::ATTR_DEFAULT_FETCH_MODE] = $mode;
        return true;
    }
}
