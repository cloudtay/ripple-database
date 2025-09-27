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

use function pack;
use function str_pad;
use function strlen;
use function substr;

/**
 * 基础数据类型编码器
 *
 * @see: https://dev.mysql.com/doc/dev/mysql-server/latest/page_protocol_basic_dt_integers.html
 * @see: https://dev.mysql.com/doc/dev/mysql-server/latest/page_protocol_basic_dt_strings.html
 */
class Encode
{
    public const  Decimal = 0x00;
    public const  Tiny = 0x01;
    public const  Short = 0x02;
    public const  Long = 0x03;
    public const  Float = 0x04;
    public const  Double = 0x05;
    public const  Null = 0x06;
    public const  Timestamp = 0x07;
    public const  LongLong = 0x08;
    public const  Int24 = 0x09;
    public const  Date = 0x0a;
    public const  Time = 0x0b;
    public const  Datetime = 0x0c;
    public const  Year = 0x0d;
    public const  NewDate = 0x0e; // 内部使用, 协议中不使用, 参见 Date
    public const  Varchar = 0x0f;
    public const  Bit = 0x10;
    public const  Timestamp2 = 0x11; // 内部使用, 协议中不使用, 参见 Timestamp
    public const  Datetime2 = 0x12; // 内部使用, 协议中不使用, 参见 DateTime
    public const  Time2 = 0x13; // 内部使用, 协议中不使用, 参见 Time
    public const  Json = 0xf5;
    public const  NewDecimal = 0xf6;
    public const  Enum = 0xf7;
    public const  Set = 0xf8;
    public const  TinyBlob = 0xf9;
    public const  MediumBlob = 0xfa;
    public const  LongBlob = 0xfb;
    public const  Blob = 0xfc;
    public const  VarString = 0xfd;
    public const  String = 0xfe;
    public const  Geometry = 0xff;

    public const INT_1 = 0x01;
    public const INT_2 = 0x02;
    public const INT_3 = 0x03;
    public const INT_4 = 0x04;
    public const INT_6 = 0x06;
    public const INT_8 = 0x08;

    /**
     * 编码固定长度整数
     * @param int $value  要编码的整数
     * @param int $length 整数的字节长度
     * @return string 编码后的字节串
     * @throws InvalidArgumentException
     */
    public static function FixedLengthInteger(int $value, int $length): string
    {
        return match ($length) {
            self::INT_1 => pack('C', $value),
            self::INT_2 => pack('v', $value),
            // 3 字节小端, 取 32 位小端整数的低 3 字节
            self::INT_3 => substr(pack('V', $value & 0xFFFFFF), 0, 3),
            self::INT_4 => pack('V', $value),
            // 6 字节小端, 低 4 字节 + 高 2 字节(可移植实现, 不依赖指针宽度)
            self::INT_6 => pack('V', $value & 0xFFFFFFFF) . pack('v', ($value >> 32) & 0xFFFF),
            // 8 字节小端, 可移植拼接(低 4 字节 + 高 4 字节)
            self::INT_8 => pack('V', $value & 0xFFFFFFFF) . pack('V', ($value >> 32) & 0xFFFFFFFF),
            default     => throw new InvalidArgumentException('Invalid length for fixed-length integer.')
        };
    }

    /**
     * 编码固定长度字符串
     * @param string $value  要编码的字符串
     * @param int    $length 目标编码长度
     * @return string 编码后的固定长度字符串
     * @throws InvalidArgumentException
     */
    public static function FixedLengthString(string $value, int $length): string
    {
        if (strlen($value) > $length) {
            throw new InvalidArgumentException("String length exceeds fixed length of {$length}.");
        }

        return str_pad($value, $length, "\0");
    }

    /**
     * 编码以空字符结尾的字符串（Null-Terminated String）
     * @param string $value 要编码的字符串
     * @return string 以 "\0" 结尾的编码结果
     */
    public static function NullTerminatedString(string $value): string
    {
        return $value . "\0";
    }

    /**
     * 编码变长字符串（前置长度编码）
     * @param string $str 原始字符串
     * @return string 长度编码整数 + 字符串本体
     */
    public static function VariableLengthString(string $str): string
    {
        $length = strlen($str);
        $lengthEncoded = self::LengthEncodedInteger($length);
        return $lengthEncoded . $str;
    }

    /**
     * 编码长度编码整数（Length-Encoded Integer）
     * @param int $value 要编码的整数
     * @return string 编码后的字节串
     */
    public static function LengthEncodedInteger(int $value): string
    {
        if ($value < 0xfc) {
            return pack('C', $value);
        } elseif ($value <= 0xffff) {
            // 0xFC + 2 字节小端整数
            return pack('C', 0xfc) . pack('v', $value);
        } elseif ($value <= 0xffffff) {
            // 0xFD + 3 字节小端整数
            $lo2 = pack('v', $value & 0xFFFF);
            $hi1 = pack('C', ($value >> 16) & 0xFF);
            return pack('C', 0xfd) . $lo2 . $hi1;
        } else {
            // 0xFE + 8 字节小端整数（低 4 字节 + 高 4 字节）
            $lo4 = pack('V', $value & 0xFFFFFFFF);
            $hi4 = pack('V', ($value >> 32) & 0xFFFFFFFF);
            return pack('C', 0xfe) . $lo4 . $hi4;
        }
    }

    /**
     * 编码长度编码字符串（Length-Encoded String）
     * @param string $value 要编码的字符串
     * @return string 长度编码整数 + 字符串本体
     */
    public static function LengthEncodedString(string $value): string
    {
        return self::LengthEncodedInteger(strlen($value)) . $value;
    }
}
