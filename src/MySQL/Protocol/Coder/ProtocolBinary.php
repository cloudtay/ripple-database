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
use Ripple\Database\MySQL\Constant\Type;
use Ripple\Database\MySQL\Data\Column;

use function intval;
use function pack;
use function preg_match;
use function sprintf;
use function str_pad;
use function strval;
use function unpack;
use function floatval;
use function ord;
use function substr;
use function round;

class ProtocolBinary
{
    /**
     * 根据列类型从内容中解析值
     * @param string $content 内容字符串的引用
     * @param Column $column 列类型
     * @return string|int|float
     */
    public static function fromString(string &$content, Column $column): string|int|float
    {
        return match ($column->type) {
            // 可变长度字符串 / BLOB / JSON
            Type::STRING,
            Type::VARCHAR,
            Type::VAR_STRING,
            Type::ENUM,
            Type::SET,
            Type::LONG_BLOB,
            Type::MEDIUM_BLOB,
            Type::BLOB,
            Type::TINY_BLOB,
            Type::GEOMETRY,
            Type::BIT,
            Type::DECIMAL,
            Type::NEWDECIMAL,
            Type::JSON => Decode::LengthEncodedString($content),

            // 定长整数
            Type::TINY => Decode::FixedLengthInteger($content, 1),
            Type::SHORT => Decode::FixedLengthInteger($content, 2),
            Type::YEAR => (string)Decode::FixedLengthInteger($content, 2),
            Type::INT24 => Decode::FixedLengthInteger($content, 3),
            Type::LONG => Decode::FixedLengthInteger($content, 4),
            Type::LONGLONG => Decode::FixedLengthInteger($content, 8),

            // 浮点
            Type::FLOAT => ProtocolBinary::decodeFloat($content, 6),
            Type::DOUBLE => ProtocolBinary::decodeDouble($content, $column->decimals),

            // 日期 / 时间
            Type::DATE => ProtocolBinary::decodeDate($content),
            Type::DATETIME => ProtocolBinary::decodeDatetime($content),
            Type::TIMESTAMP => ProtocolBinary::decodeDatetime($content),
            Type::TIME => ProtocolBinary::decodeTime($content),

            default => throw new InvalidArgumentException("Unknown column type: {$column->type}"),
        };
    }

    /**
     * 解析 MySQL FLOAT（单精度）类型
     * @param string $content 内容引用
     * @param int $decimals 小数位数
     * @return float
     */
    public static function decodeFloat(string &$content, int $decimals = 6): float
    {
        // 从内容中读取 4 字节
        $rawValue = Decode::FixedLengthString($content, 4);

        // unpack 为 PHP float（单精度）
        $value = unpack('f', $rawValue)[1];

        // 根据列定义的精度 round
        return round($value, $decimals);
    }

    /**
     * 解析 MySQL DOUBLE（双精度）类型
     * @param string $content 内容引用
     * @param int $decimals 小数位数
     * @return float
     */
    public static function decodeDouble(string &$content, int $decimals = 15): float
    {
        // 从内容中读取 8 字节
        $rawValue = Decode::FixedLengthString($content, 8);

        // unpack 为 PHP float（双精度）
        $value = unpack('d', $rawValue)[1];

        // 根据列定义的精度 round
        return round($value, $decimals);
    }


    /**
     * @param string $content
     * @return string
     */
    public static function decodeDate(string &$content): string
    {
        $length = Decode::FixedLengthInteger($content, 1);
        if ($length === 0) {
            return '0000-00-00';
        }

        $year = Decode::FixedLengthInteger($content, 2);
        $month = Decode::FixedLengthInteger($content, 1);
        $day = Decode::FixedLengthInteger($content, 1);

        //        if ($length > 4) {
        //            Decode::skip($content, 1);
        //            Decode::skip($content, 1);
        //            Decode::skip($content, 1);
        //            $length > 7 && Decode::skip($content, 4);
        //        }

        Decode::skip($content, $length > 7 ? 7 : ($length > 4 ? 3 : 0));

        return sprintf('%04d-%02d-%02d', $year, $month, $day);
    }

    /**
     * @param string $content
     * @return string
     */
    public static function decodeDatetime(string &$content): string
    {
        $length = Decode::FixedLengthInteger($content, 1);
        if ($length === 0) {
            return '0000-00-00 00:00:00';
        }

        $year = Decode::FixedLengthInteger($content, 2);
        $month = Decode::FixedLengthInteger($content, 1);
        $day = Decode::FixedLengthInteger($content, 1);
        $hour = $minute = $second = 0;

        if ($length > 4) {
            $hour = Decode::FixedLengthInteger($content, 1);
            $minute = Decode::FixedLengthInteger($content, 1);
            $second = Decode::FixedLengthInteger($content, 1);
            $length > 7 && Decode::FixedLengthInteger($content, 4);
        }

        return sprintf('%04d-%02d-%02d %02d:%02d:%02d', $year, $month, $day, $hour, $minute, $second);
    }

    /**
     * @param string $content
     * @return string
     */
    public static function decodeTimestamp(string &$content): string
    {
        $length = Decode::FixedLengthInteger($content, 1);
        if ($length === 0) {
            return '0000-00-00 00:00:00';
        }

        $year = Decode::FixedLengthInteger($content, 2);
        $month = Decode::FixedLengthInteger($content, 1);
        $day = Decode::FixedLengthInteger($content, 1);
        $hour = $minute = $second = $microsecond = 0;

        if ($length > 4) {
            $hour = Decode::FixedLengthInteger($content, 1);
            $minute = Decode::FixedLengthInteger($content, 1);
            $second = Decode::FixedLengthInteger($content, 1);
            $length > 7 && Decode::FixedLengthInteger($content, 4);
        }

        return sprintf('%04d-%02d-%02d %02d:%02d:%02d.%06d', $year, $month, $day, $hour, $minute, $second, $microsecond);
        //        return sprintf('%04d-%02d-%02d %02d:%02d:%02d', $year, $month, $day, $hour, $minute, $second);
    }

    /**
     * Decode MySQL binary protocol TIME type
     *
     * @param string $content Binary content, passed by reference. Will consume bytes.
     * @return string Formatted time string, e.g. "-12 03:04:05.123456" or "00:00:00"
     */
    public static function decodeTime(string &$content): string
    {
        // 取长度字节
        $length = ord($content[0]);
        $content = substr($content, 1);

        if ($length === 0) {
            return '00:00:00';
        }

        // 读取固定长度字段
        $isNegative = ord($content[0]);
        $days = unpack('V', substr($content, 1, 4))[1]; // 4-byte unsigned int, little-endian
        $hours = ord($content[5]);
        $minutes = ord($content[6]);
        $seconds = ord($content[7]);
        $content = substr($content, 8); // 消耗掉已读取的字节

        $microseconds = 0;
        if ($length === 12) {
            $microseconds = unpack('V', substr($content, 0, 4))[1];
            $content = substr($content, 4);
        }

        // 构造时间字符串
        $sign = $isNegative ? '-' : '';
        $dayPart = $days > 0 ? $days . ' ' : '';
        $timePart = sprintf('%02d:%02d:%02d', $hours, $minutes, $seconds);
        if ($microseconds > 0) {
            //            $timePart .= sprintf('.%06d', $microseconds);
        }

        return $sign . $dayPart . $timePart;
    }


    /**
     * @param mixed $value
     * @param Type|null $type
     * @return string
     */
    public static function encode(mixed $value, Type $type = null): string
    {
        return match ($type) {
            Type::NULL => '',

            // 整数类型
            Type::TINY,
            Type::SHORT,
            Type::YEAR,
            Type::INT24,
            Type::LONG,
            Type::LONGLONG => Encode::FixedLengthInteger(intval($value), match ($type) {
                Type::TINY => 1,
                Type::SHORT, Type::YEAR => 2,
                Type::INT24 => 3,
                Type::LONG => 4,
                Type::LONGLONG => 8,
                default => throw new InvalidArgumentException("Unsupported type for encoding: {$type->name}"),
            }),

            // 浮点类型
            Type::FLOAT => ProtocolBinary::encodeFloatDouble(floatval($value), 4),
            Type::DOUBLE => ProtocolBinary::encodeFloatDouble(floatval($value), 8),

            // 字符串/可变长度
            Type::STRING, Type::VARCHAR, Type::VAR_STRING, Type::ENUM, Type::SET,
            Type::LONG_BLOB, Type::MEDIUM_BLOB, Type::BLOB, Type::TINY_BLOB,
            Type::GEOMETRY, Type::DECIMAL, Type::NEWDECIMAL,
            Type::JSON => Encode::VariableLengthString(strval($value)),

            // 日期/时间
            Type::DATE, Type::DATETIME, Type::TIMESTAMP => ProtocolBinary::encodeDateDatetimeTimestamp($value),
            Type::TIME => ProtocolBinary::encodeTime($value),

            // 布尔类型
            Type::BOOL => Encode::FixedLengthInteger($value ? 1 : 0, 1),
            default => throw new InvalidArgumentException("Unsupported type for parameter encoding: {$type->name}"),
        };
    }

    /**
     * @param float $value
     * @param int $length
     * @return string
     */
    public static function encodeFloatDouble(float $value, int $length): string
    {
        return match ($length) {
            4 => pack('f', $value),
            8 => pack('d', $value),
            default => throw new InvalidArgumentException('Invalid length for float/double encoding.')
        };
    }

    /**
     * @param string $value
     * @return string
     */
    public static function encodeDateDatetimeTimestamp(string $value): string
    {
        $pattern = '/^(\d{4})-(\d{2})-(\d{2})(?: (\d{2}):(\d{2}):(\d{2})(?:\.(\d{1,6}))?)?$/';
        if (!preg_match($pattern, $value, $matches)) {
            throw new InvalidArgumentException("Invalid date/datetime format: $value");
        }

        $year = (int)$matches[1];
        $month = (int)$matches[2];
        $day = (int)$matches[3];
        $hour = $minute = $second = $microsecond = 0;

        $length = 4;
        if (isset($matches[4])) {
            $hour = intval($matches[4]);
            $minute = intval($matches[5]);
            $second = intval($matches[6]);
            $length = 7;
            if (isset($matches[7])) {
                $microsecond = intval(str_pad($matches[7], 6, '0'));
                $length = 11;
            }
        }

        $encoded = Encode::FixedLengthInteger($length, 1)
            . Encode::FixedLengthInteger($year, 2)
            . Encode::FixedLengthInteger($month, 1)
            . Encode::FixedLengthInteger($day, 1);

        if ($length > 4) {
            $encoded .= Encode::FixedLengthInteger($hour, 1)
                . Encode::FixedLengthInteger($minute, 1)
                . Encode::FixedLengthInteger($second, 1);
            if ($length > 7) {
                $encoded .= Encode::FixedLengthInteger($microsecond, 4);
            }
        }

        return $encoded;
    }

    /**
     * @param string $value
     * @return string
     */
    public static function encodeTime(string $value): string
    {
        $pattern = '/^(-)?(?:(\d+) )?(\d{2}):(\d{2}):(\d{2})(?:\.(\d{1,6}))?$/';
        if (!preg_match($pattern, $value, $matches)) {
            throw new InvalidArgumentException("Invalid time format: $value");
        }

        $isNegative = !empty($matches[1]) ? 1 : 0;
        $days = isset($matches[2]) ? (int)$matches[2] : 0;
        $hour = intval($matches[3]);
        $minute = intval($matches[4]);
        $second = intval($matches[5]);
        $microsecond = isset($matches[6]) ? intval(str_pad($matches[6], 6, '0')) : 0;

        $length = 8 + ($microsecond > 0 ? 4 : 0);
        $encoded = Encode::FixedLengthInteger($length, 1)
            . Encode::FixedLengthInteger($isNegative, 1)
            . Encode::FixedLengthInteger($days, 4)
            . Encode::FixedLengthInteger($hour, 1)
            . Encode::FixedLengthInteger($minute, 1)
            . Encode::FixedLengthInteger($second, 1);

        if ($microsecond > 0) {
            $encoded .= Encode::FixedLengthInteger($microsecond, 4);
        }

        return $encoded;
    }
}
