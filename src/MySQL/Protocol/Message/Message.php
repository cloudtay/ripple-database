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

namespace Ripple\Database\MySQL\Protocol\Message;

use Ripple\Database\MySQL\Exception\MySQLException;

use function strlen;

class Message
{
    /**
     * @docs https://dev.mysql.com/doc/dev/mysql-server/9.3.0/page_protocol_basic_ok_packet.html
     * @docs https://dev.mysql.com/doc/dev/mysql-server/9.3.0/page_protocol_basic_eof_packet.html
     * @docs https://dev.mysql.com/doc/dev/mysql-server/9.3.0/page_protocol_basic_err_packet.html
     * @param string $content
     * @param bool $expectingStatement
     * @return OkPacket|ErrPacket|EofPacket|StatementOkPacket|null
     * @throws MySQLException
     */
    public static function decode(string &$content, bool $expectingStatement = false): OkPacket|ErrPacket|EofPacket|StatementOkPacket|null
    {
        if ($content[0] === "\xff") {
            return ErrPacket::fromString($content);
        } elseif ($content[0] === "\0") {
            if (strlen($content) === 2 && $content[1] === "\0") {
                return new EofPacket(0, 0, 0);
            }

            if ($content === "\x00") {
                return new OkPacket();
            }

            if ($expectingStatement) {
                return StatementOkPacket::fromString($content);
            }

            // OK: header = 0 and length of packet >= 7
            return OkPacket::fromString($content);
        } elseif ($content[0] === "\xfe" && strlen($content) < 9) {
            return EofPacket::fromString($content);
        }

        return null;
    }

    /**
     * @param string &$content
     * @param bool $expectingStatement
     * @return OkPacket|ErrPacket|EofPacket|StatementOkPacket|string
     * @throws MySQLException
     */
    public static function decodeOrContent(string &$content, bool $expectingStatement = false): OkPacket|ErrPacket|EofPacket|StatementOkPacket|string
    {
        if ($result = Message::decode($content, $expectingStatement)) {
            return $result;

        }
        return $content;
    }
}
