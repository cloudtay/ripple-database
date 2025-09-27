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

namespace Ripple\Database\MySQL\Protocol;

use function hash;
use function password_hash;
use function sha1;
use function substr;

use const PASSWORD_ARGON2I;
use const PASSWORD_BCRYPT;

/**
 * @see https://dev.mysql.com/doc/dev/mysql-server/latest/dir_224962caae460612c2a6474fa64a2b05.html
 */
class Encrypt
{
    /**
     * 使用本机密码加密算法
     * 注: `mysql_native_password` MySQL 5.6及更早的默认身份验证插件
     * @param string $password 用户密码
     * @param string $salt     盐值
     * @return string 加密密码
     */
    public static function nativePassword(string $password, string $salt): string
    {
        $hash = sha1($password, true);
        return $hash ^ sha1(substr($salt, 0, 20) . sha1($hash, true), true);
    }

    /**
     * 使用SHA-256加密算法
     * @param string $password 用户密码
     * @param string $salt     盐值
     * @return string 加密密码
     */
    public static function sha2Password(string $password, string $salt): string
    {
        $digestStage1 = Encrypt::hashSHA256($password);
        $digestStage2 = Encrypt::hashSHA256($digestStage1);
        $saltStage1   = Encrypt::hashSHA256($digestStage2 . substr($salt, 0, 20));
        return $digestStage1 ^ $saltStage1;
    }

    /**
     * 计算SHA-256哈希值
     * @param string $data 输入数据
     * @return string 哈希值
     */
    private static function hashSHA256(string $data): string
    {
        return hash("sha256", $data, true);
    }

    /**
     * 使用SHA-1加密算法
     * @param string $password 用户密码
     * @param string $salt     盐值
     * @return string 加密密码
     */
    public static function sha1Password(string $password, string $salt): string
    {
        return sha1($password . $salt);
    }

    /**
     * 使用BCRYPT加密算法
     * @param string $password 用户密码
     * @return string 加密密码
     */
    public static function bcryptPassword(string $password): string
    {
        return password_hash($password, PASSWORD_BCRYPT);
    }

    /**
     * 使用Argon2加密算法
     * @param string $password 用户密码
     * @return string 加密密码
     */
    public static function argon2Password(string $password): string
    {
        return password_hash($password, PASSWORD_ARGON2I);
    }
}
