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

namespace Ripple\Database\MySQL;

use Ripple\Database\MySQL\Exception\ConnectionException;
use Ripple\Database\MySQL\Protocol\Coder\Encode;
use Ripple\Database\MySQL\Protocol\Coder\Decode;
use Ripple\Runtime\Scheduler;
use Ripple\Stream;
use Throwable;

use function array_merge;
use function array_shift;
use function strlen;
use function substr;
use function implode;
use function is_array;
use function stream_set_blocking;

class Connection
{
    /**
     * 读缓冲区
     * @var string
     */
    protected string $buffer = '';

    /**
     * 未消费的数据包队列
     */
    protected array $pendingPackets = [];

    /**
     * 数据包序列号
     * @var int
     */
    protected int $sequenceId = -1;

    /**
     * @var Stream
     */
    private Stream $stream;

    /**
     * @param string $server
     */
    public function __construct(string $server)
    {
        try {
            $this->stream = Stream::connect($server);
            stream_set_blocking($this->stream->resource, false);
        } catch (Stream\Exception\ConnectionException $e) {
            throw new ConnectionException($e->getMessage(), $e->getCode(), $e);
        }
    }

    /**
     * 优先从待处理队列中获取, 如果队列为空则等待新数据包
     * @return string
     * @throws ConnectionException
     * @throws Throwable
     */
    public function waitPayload(): string
    {
        if (!empty($this->pendingPackets)) {
            return array_shift($this->pendingPackets);
        }

        $packages = $this->waitPayloads();
        $package = array_shift($packages);
        $this->pendingPackets = array_merge($this->pendingPackets, $packages);
        return $package;
    }

    /**
     * 等待一个完整的数据包
     * @return array
     * @throws ConnectionException
     * @throws Throwable
     */
    public function waitPayloads(): array
    {
        $coroutine = \Co\current();
        $this->stream->watchRead(function () use ($coroutine) {
            try {
                $content = $this->stream->read(8192);
                if ($content === '') {
                    if ($this->stream->eof()) {
                        throw new ConnectionException("Connection closed by server.");
                    }

                    return;
                }

                $results = [];
                $this->buffer .= $content;

                // 尝试解析完整的数据包
                while (strlen($this->buffer) >= 4) {
                    $tempBuffer = $this->buffer;
                    $packetLength = Decode::FixedLengthInteger($tempBuffer, 3);
                    $receivedSequenceId = Decode::FixedLengthInteger($tempBuffer, 1);
                    $expectedSequenceId = $this->sequenceId + 1;

                    if ($receivedSequenceId !== $this->sequenceId + 1) {
                        throw new ConnectionException(
                            "Got packets out of order. Expected sequence ID {$expectedSequenceId}, got {$receivedSequenceId}",
                            1835
                        );
                    }

                    $this->sequenceId = $receivedSequenceId;
                    if (strlen($this->buffer) < $packetLength + 4) {
                        break;
                    }

                    // 提取完整的数据包
                    $packet = substr($this->buffer, 4, $packetLength);
                    $this->buffer = substr($this->buffer, $packetLength + 4);
                    $results[] = $packet;
                }

                $this->stream->unwatchRead();
                Scheduler::resume($coroutine, $results);
            } catch (Throwable $err) {
                $this->stream->unwatchRead();
                Scheduler::throw($coroutine, $err);
            }
        });

        return $coroutine->suspend();
    }

    /**
     * @return array
     */
    public function pendingPackets(): array
    {
        $list = $this->pendingPackets;
        $this->pendingPackets = [];
        return $list;
    }

    /**
     * @param array|string $packet
     * @return void
     * @throws ConnectionException
     */
    public function send(array|string $packet): void
    {
        if (is_array($packet)) {
            $packet = implode('', $packet);
        }

        if (strlen($packet) > 0xffffff) {
            throw new ConnectionException("Packet too large.");
        }

        $length = strlen($packet);
        $header = Encode::FixedLengthInteger($length, 3) . Encode::FixedLengthInteger(++$this->sequenceId, 1);

        $framed = $header . $packet;
        try {
            $this->stream->write($framed);
        } catch (Stream\Exception\ConnectionException $e) {
            throw new ConnectionException($e->getMessage());
        }
    }

    /**
     * @return void
     */
    public function resetSequenceId(): void
    {
        $this->sequenceId = -1;
    }

    /**
     * @return void
     */
    public function close(): void
    {
        $this->stream->close();
    }
}
