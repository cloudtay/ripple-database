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

namespace Ripple\Database\MySQL\Exception;

use Ripple\Database\Exception\DatabaseException;
use Ripple\Database\MySQL\Protocol\Message\ErrPacket;
use Throwable;

use function in_array;

class MySQLException extends DatabaseException
{
    /**
     * MySQL错误码子集
     * @see https://dev.mysql.com/doc/mysql-errors/8.0/en/server-error-reference.html
     */
    // 连接/会话类
    public const ER_ACCESS_DENIED_ERROR           = 1045;
    public const ER_CON_COUNT_ERROR               = 1040; // Too many connections
    public const ER_BAD_HOST_ERROR                = 1042; // Can't get hostname for your address
    public const ER_HANDSHAKE_ERROR               = 1043;
    public const ER_UNKNOWN_COM_ERROR             = 1047;
    public const ER_HOST_IS_BLOCKED               = 1129;
    public const ER_ABORTING_CONNECTION           = 1152;
    public const ER_NET_PACKET_TOO_LARGE          = 1153;
    public const ER_NET_PACKETS_OUT_OF_ORDER      = 1156;
    public const ER_NEW_ABORTING_CONNECTION       = 1184;
    public const ER_USER_LIMIT_REACHED            = 1226;

    // 客户端常见
    public const CR_SERVER_GONE_ERROR             = 2006; // MySQL server has gone away
    public const CR_SERVER_LOST                   = 2013; // Lost connection to MySQL server during query
    public const CR_COMMANDS_OUT_OF_SYNC          = 2014; // Commands out of sync; you can't run this command now

    // 语句/数据类
    public const ER_PARSE_ERROR                   = 1064; // You have an error in your SQL syntax
    public const ER_NO_SUCH_TABLE                 = 1146;
    public const ER_BAD_FIELD_ERROR               = 1054; // Unknown column
    public const ER_DUP_ENTRY                     = 1062;
    public const ER_TRUNCATED_WRONG_VALUE         = 1292;
    public const ER_NO_DEFAULT_FOR_FIELD          = 1364;
    public const ER_ROW_IS_REFERENCED             = 1451; // Cannot delete or update a parent row: a foreign key constraint fails
    public const ER_NO_REFERENCED_ROW             = 1452; // Cannot add or update a child row: a foreign key constraint fails
    public const ER_LOCK_WAIT_TIMEOUT             = 1205;
    public const ER_LOCK_DEADLOCK                 = 1213;

    /**
     * 需要关闭连接的错误集合（会话已不可用或状态不可信）
     */
    private const CONNECTION_FATAL = [
        self::ER_ACCESS_DENIED_ERROR,
        self::ER_CON_COUNT_ERROR,
        self::ER_BAD_HOST_ERROR,
        self::ER_HANDSHAKE_ERROR,
        self::ER_UNKNOWN_COM_ERROR,
        self::ER_HOST_IS_BLOCKED,
        self::ER_ABORTING_CONNECTION,
        self::ER_NET_PACKET_TOO_LARGE,
        self::ER_NET_PACKETS_OUT_OF_ORDER,
        self::ER_NEW_ABORTING_CONNECTION,
        self::ER_USER_LIMIT_REACHED,
        self::CR_SERVER_GONE_ERROR,
        self::CR_SERVER_LOST,
        self::CR_COMMANDS_OUT_OF_SYNC,
    ];

    /**
     * 语句级错误（连接可复用）
     */
    private const STATEMENT_ERRORS = [
        self::ER_PARSE_ERROR,
        self::ER_NO_SUCH_TABLE,
        self::ER_BAD_FIELD_ERROR,
        self::ER_DUP_ENTRY,
        self::ER_TRUNCATED_WRONG_VALUE,
        self::ER_NO_DEFAULT_FOR_FIELD,
        self::ER_ROW_IS_REFERENCED,
        self::ER_NO_REFERENCED_ROW,
        self::ER_LOCK_WAIT_TIMEOUT,
        self::ER_LOCK_DEADLOCK,
    ];

    /**
     * @param ErrPacket $errPacket
     * @param Throwable|null $previous
     */
    public function __construct(public readonly ErrPacket $errPacket, ?Throwable $previous = null)
    {
        parent::__construct($errPacket->sqlState, $errPacket->msg, $errPacket->code, $previous);
    }

    /**
     * 是否为需要关闭连接的致命错误
     */
    public static function isConnectionFatal(int $code): bool
    {
        return in_array($code, self::CONNECTION_FATAL, true);
    }

    /**
     * 是否为语句级错误
     */
    public static function isStatementError(int $code): bool
    {
        return in_array($code, self::STATEMENT_ERRORS, true);
    }
}
