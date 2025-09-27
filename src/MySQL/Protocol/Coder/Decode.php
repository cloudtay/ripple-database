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

namespace Ripple\Database\MySQL\Protocol\Coder;

use InvalidArgumentException;

use function dechex;
use function ord;
use function str_repeat;
use function strlen;
use function strpos;
use function substr;
use function unpack;

use const PHP_INT_SIZE;

/**
 * 基础数据类型解析器
 * @see: https://dev.mysql.com/doc/dev/mysql-server/latest/page_protocol_basic_dt_integers.html
 * @see: https://dev.mysql.com/doc/dev/mysql-server/latest/page_protocol_basic_dt_strings.html
 */
class Decode
{
    /**
     * 从内容中读取固定长度整数（Little Endian）
     * @param string $content 内容字符串的引用
     * @param int    $length  要读取的整数长度（1,2,3,4,6,8）
     * @return int 解析后的整数（在 32-bit PHP 上 length>4 会抛异常）
     * @throws InvalidArgumentException
     */
    public static function FixedLengthInteger(string &$content, int $length): int
    {
        $available = strlen($content);
        if ($available < $length) {
            throw new InvalidArgumentException("Not enough data in content for length {$length}. available={$available}");
        }

        $buf = substr($content, 0, $length);

        switch ($length) {
            case 1:
                $value = ord($buf[0]);
                break;

            case 2:
                $arr = unpack('v', $buf); // unsigned short, little-endian
                $value = $arr[1];
                break;

            case 3:
                // pad one zero to make 4 bytes little-endian
                $arr = unpack('V', $buf . "\0"); // unsigned long (32-bit little-endian)
                $value = $arr[1];
                break;

            case 4:
                $arr = unpack('V', $buf);
                $value = $arr[1];
                break;

            case 6:
                if (PHP_INT_SIZE < 8) {
                    throw new InvalidArgumentException('Parsing 6-byte integer requires 64-bit PHP. Upgrade PHP or handle as string.');
                }
                $lo = unpack('V', substr($buf, 0, 4))[1];
                $hi = unpack('v', substr($buf, 4, 2))[1]; // 2 bytes little-endian
                // 合并成 64-bit unsigned: hi << 32 | lo
                $value = ($hi << 32) | $lo;
                break;

            case 8:
                if (PHP_INT_SIZE < 8) {
                    throw new InvalidArgumentException('Parsing 8-byte integer requires 64-bit PHP. Upgrade PHP or handle as string.');
                }
                $parts = unpack('V2', $buf); // [1]=low32, [2]=high32 (little-endian)
                $lo = $parts[1];
                $hi = $parts[2];
                $value = ($hi << 32) | $lo;
                break;

            default:
                throw new InvalidArgumentException("Invalid length for fixed-length integer: {$length}");
        }

        // 消费流
        $content = substr($content, $length);
        return $value;
    }

    /**
     * 从内容中读取固定长度字符串
     * @param string $content 内容字符串的引用
     * @param int    $length  要读取的字符串长度
     * @return string 解析后的字符串
     * @throws InvalidArgumentException
     */
    public static function FixedLengthString(string &$content, int $length): string
    {
        if (strlen($content) < $length) {
            throw new InvalidArgumentException('Not enough data for FixedLengthString.');
        }

        $value   = substr($content, 0, $length);
        $content = substr($content, $length); // 移除已读取的字节
        return $value;
    }

    /**
     * 从内容中读取空终止字符串
     * @param string $content 内容字符串的引用
     * @return string 解析后的字符串
     */
    public static function NullTerminatedString(string &$content): string
    {
        $nullPos = strpos($content, "\0");

        if ($nullPos === false) {
            $value   = $content;
            $content = ''; // 提取后清空内容
            return $value;
        }

        $value   = substr($content, 0, $nullPos);
        $content = substr($content, $nullPos + 1); // 移除空字符
        return $value;
    }

    /**
     * 从内容中读取长度编码整数
     * @param string $content 内容字符串的引用
     * @return int 解析后的长度编码整数
     * @throws InvalidArgumentException
     */
    public static function LengthEncodedInteger(string &$content): int
    {
        if (empty($content)) {
            throw new InvalidArgumentException('Content is empty.');
        }

        $firstByte = ord($content[0]);
        $content   = substr($content, 1); // 移除第一个字节

        return match ($firstByte) {
            0xfc    => self::extractLengthEncodedInteger($content, 2),
            0xfd    => self::extractLengthEncodedInteger($content, 3),
            0xfe    => self::extractLengthEncodedInteger($content, 8),
            default => $firstByte,
        };
    }

    private static function extractLengthEncodedInteger(string &$content, int $bytes): int
    {
        if (strlen($content) < $bytes) {
            throw new InvalidArgumentException("Not enough data for LengthEncodedInteger (0x" . dechex(0xfc + ($bytes - 2)) . ").");
        }

        $value = unpack('V', substr($content, 0, $bytes) . str_repeat("\0", 4 - $bytes))[1];
        $content = substr($content, $bytes);
        return $value;
    }

    /**
     * 从内容中读取长度编码字符串
     * @param string $content 内容字符串的引用
     * @return string 解析后的字符串
     * @throws InvalidArgumentException
     */
    public static function LengthEncodedString(string &$content): string
    {
        $length = self::LengthEncodedInteger($content);
        if (strlen($content) < $length) {
            throw new InvalidArgumentException('Not enough data for LengthEncodedString.');
        }

        $value   = substr($content, 0, $length);
        $content = substr($content, $length); // 移除已读取的字节
        return $value;
    }

    /**
     * 读取数据包的剩余部分作为字符串
     * @param string $content 内容字符串的引用
     * @return string 数据包的剩余部分
     */
    public static function RestOfPacketString(string &$content): string
    {
        $value   = $content;
        $content = '';
        return $value;
    }

    /**
     * @param string $content
     * @return string
     */
    public static function VariableLengthString(string &$content): string
    {
        return self::LengthEncodedString($content);
    }

    /**
     * 只移动内容指针, 不解析数据
     * @param string $content 内容字符串的引用
     * @param int    $length  要跳过的字节数
     * @throws InvalidArgumentException
     */
    public static function skip(string &$content, int $length): void
    {
        $content = substr($content, $length);
    }
}
