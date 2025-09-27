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

use Ripple\Database\MySQL\Client;
use Ripple\Database\MySQL\Constant\Capabilities;
use Ripple\Database\MySQL\Protocol\Coder\Decode;

class OkPacket
{
    /**
     * @param int|null    $title
     * @param int|null    $affectedRows
     * @param int|null    $insertId
     * @param int|null    $serverStatus
     * @param int|null    $warningCount
     * @param string|null $info
     * @param string|null $sessionStateChanges
     */
    public function __construct(
        public int|null    $title = null,
        public int|null    $affectedRows = null,
        public int|null    $insertId = null,
        public int|null    $serverStatus = null,
        public int|null    $warningCount = null,
        public string|null $info = null,
        public string|null $sessionStateChanges = null
    ) {
    }

    /**
     * @param string $content
     * @return OkPacket
     */
    public static function fromString(string &$content): OkPacket
    {
        $title        = Decode::FixedLengthInteger($content, 1);
        $affectedRows = Decode::LengthEncodedInteger($content);
        $insertId     = Decode::LengthEncodedInteger($content);
        if (Client::capabilities() & Capabilities::CLIENT_PROTOCOL_41->value) {
            $serverStatus = Decode::FixedLengthInteger($content, 2);
            $warningCount = Decode::FixedLengthInteger($content, 2);
        } elseif (Client::capabilities() & Capabilities::CLIENT_TRANSACTIONS->value) {
            $serverStatus = Decode::FixedLengthInteger($content, 2);
        }

        if (Client::capabilities() & Capabilities::CLIENT_SESSION_TRACK->value) {
            $info = Decode::LengthEncodedString($content);
        } else {
            $info = Decode::NullTerminatedString($content);
        }

        return new OkPacket(
            $title,
            $affectedRows,
            $insertId,
            $serverStatus ?? null,
            $warningCount ?? null,
            $info,
            $sessionStateChanges ?? null
        );
    }

    /**
     * @return array
     */
    public function toArray(): array
    {
        return [
            'title'               => $this->title,
            'affectedRows'        => $this->affectedRows,
            'insertId'            => $this->insertId,
            'serverStatus'        => $this->serverStatus,
            'warningCount'        => $this->warningCount,
            'info'                => $this->info,
            'sessionStateChanges' => $this->sessionStateChanges,
        ];
    }
}
